<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtTrafficRecord;
use Plugin\ProviderBridge\Models\ExtTrafficSnapshot;
use Plugin\ProviderBridge\Models\ExtTrafficSyncState;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Providers\Vox\DTO\TrafficDTO;
use Throwable;

/**
 * 统一流量账本（PROJECT_SPEC 7）。
 *
 * U_total = U_self + U_vox，R = max(0, L - U_total)
 * - L 取 Xboard 用户 transfer_enable（bytes；0 表示不限）
 * - U_self 取 Xboard 原生 u + d（bytes）
 * - U_vox 取 Vox 按日明细在「Xboard 账期」内的汇总（不是 UTC 月用量）
 *
 * 下发限额策略：vox_limit_gb = (Vox 当月已用 + 剩余额度 × 安全余量) / 10^9
 * 这样 Vox 的月计数器触顶恰好对应共享额度的剩余部分，且不改变本地账本口径。
 */
class TrafficManager
{
    /** Vox 的 1 GB = 10^9 字节（与 Xboard 的 GiB 不同） */
    public const VOX_GB_BYTES = 1_000_000_000;

    /** 下发给 Vox 的最小限额（GB）。注意上游 0 表示「不限」，绝不能发 0 表示用尽 */
    public const MIN_LIMIT_GB = 0.01;

    /** 同一用户两次快照的最小间隔（秒），避免账本表膨胀 */
    public const SNAPSHOT_MIN_INTERVAL = 600;

    /** 快照保留天数 */
    public const SNAPSHOT_RETENTION_DAYS = 30;

    public function __construct(
        private readonly ProviderService $providerService,
        private readonly EntitlementService $entitlement,
    ) {
    }

    /**
     * 采样并核算单个用户的共享额度，必要时调整上游限额或暂停。
     *
     * @return array<string, mixed>
     */
    public function syncUser(User $user): array
    {
        // 额度耗尽时仍必须进入同步流程：需要暂停上游并压低限额。
        if (!$this->entitlement->resolveBase($user)) {
            return $this->result($user, 'skipped_no_entitlement');
        }

        try {
            $provider = $this->providerService->getVoxProvider();
            $client = $this->providerService->getVoxClient();
        } catch (\RuntimeException) {
            return $this->result($user, 'skipped_no_provider');
        }

        $binding = ExtUserBinding::query()
            ->where('provider_id', $provider->id)
            ->where('xboard_user_id', $user->id)
            ->first();

        if (!$binding || $binding->status === ExtUserBinding::STATUS_DELETED) {
            return $this->result($user, 'skipped_no_binding');
        }

        [$startTs, $endTs] = $this->cycle($user);

        try {
            $traffic = TrafficDTO::fromArray(
                $client->getTraffic($binding->external_id, $this->daysWindow($startTs)),
                $binding->external_id
            );

            $startDate = CarbonImmutable::createFromTimestampUTC($startTs)->toDateString();
            $endDate = $endTs !== null
                ? CarbonImmutable::createFromTimestampUTC($endTs)->toDateString()
                : null;
            $cycleUsage = $this->cycleUsage(
                (int) $provider->id,
                (int) $user->id,
                $startDate,
                $endDate,
                $traffic,
            );
            $voxCycleUsed = $cycleUsage['bytes'];
            $fallback = $cycleUsage['fallback_to_month'];

            // 明细和采样状态一起落库；后续限额 PATCH 失败不抹掉已成功取得的用量。
            DB::transaction(function () use ($provider, $user, $binding, $traffic, $voxCycleUsed, $fallback, $startTs, $endTs) {
                $this->storeDailyRecords((int) $provider->id, (int) $user->id, $binding->external_id, $traffic->daily);
                ExtTrafficSyncState::query()->updateOrCreate(
                    ['provider_id' => $provider->id, 'xboard_user_id' => $user->id],
                    [
                        'status' => 'success', 'attempted_at' => now(), 'succeeded_at' => now(),
                        'vox_used_bytes' => $voxCycleUsed,
                        'vox_month_used_bytes' => (int) $traffic->month['total_bytes'],
                        'cycle_started_at' => $startTs, 'cycle_ends_at' => $endTs,
                        'cycle_fallback_to_month' => $fallback,
                    ]
                );
            });
        } catch (Throwable $e) {
            ExtTrafficSyncState::query()->updateOrCreate(
                ['provider_id' => $provider->id, 'xboard_user_id' => $user->id],
                ['status' => 'failed', 'attempted_at' => now()]
            );
            throw $e;
        }

        $quota = max(0, (int) ($user->transfer_enable ?? 0));
        $selfUsed = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        $monthUsed = (int) $traffic->month['total_bytes'];

        $action = ExtTrafficSnapshot::ACTION_NOOP;
        $limitGb = null;
        // 与原生 UserService::isAvailable 一致：transfer_enable <= 0 表示不可用，
        // 不是不限流量。此时必须暂停上游并压低限额，避免继续计费。
        $remaining = $quota > 0 ? max(0, $quota - $selfUsed - $voxCycleUsed) : 0;

        if ($quota <= 0 || $remaining <= 0) {
            $action = ExtTrafficSnapshot::ACTION_EXHAUSTED;
            if ($binding->status === ExtUserBinding::STATUS_ACTIVE) {
                (new AccountManager($client, $provider))->suspendEntitlement($binding);
                $action = ExtTrafficSnapshot::ACTION_SUSPENDED_EXHAUSTED;
            }
            // 用尽时把限额压到当前月用量之上仅 0.01GB，避免上游继续放量
            $limitGb = $this->targetLimitGb($monthUsed, 0);
            if ($this->shouldUpdateLimit((int) $provider->id, (int) $user->id, $limitGb)) {
                $client->updateUser($binding->external_id, ['traffic_limit_gb' => $limitGb]);
            }
        } else {
            $limitGb = $this->targetLimitGb($monthUsed, $remaining);

            if ($this->shouldUpdateLimit((int) $provider->id, (int) $user->id, $limitGb)) {
                $client->updateUser($binding->external_id, ['traffic_limit_gb' => $limitGb]);
                $action = ExtTrafficSnapshot::ACTION_LIMIT_UPDATED;
            }

            // 提高限额后上游会自动恢复被 traffic_limit 暂停的用户，本地状态同步收敛
            if ($action === ExtTrafficSnapshot::ACTION_LIMIT_UPDATED
                && $binding->status !== ExtUserBinding::STATUS_ACTIVE) {
                try {
                    (new AccountManager($client, $provider))->ensureEntitlement($binding);
                } catch (Throwable $e) {
                    Log::warning('ProviderBridge resume after limit raise failed', [
                        'user_id' => $user->id,
                        'error' => mb_substr($e->getMessage(), 0, 200),
                    ]);
                }
            }
        }

        $this->maybeSnapshot(
            $provider,
            $user,
            $binding,
            $quota,
            $selfUsed,
            $voxCycleUsed,
            $monthUsed,
            $remaining,
            $limitGb,
            $action,
            $startTs,
            $endTs,
        );

        return $this->result($user, $action, [
            'quota_bytes' => $quota,
            'self_used_bytes' => $selfUsed,
            'vox_used_bytes' => $voxCycleUsed,
            'vox_month_used_bytes' => $monthUsed,
            'remaining_bytes' => $remaining,
            'vox_traffic_limit_gb' => $limitGb,
            'cycle_fallback_to_month' => $fallback,
        ]);
    }

    /**
     * 清理过期快照（由同步命令调用）。
     */
    public function prune(): int
    {
        return ExtTrafficSnapshot::query()
            ->where('sampled_at', '<', now()->subDays(self::SNAPSHOT_RETENTION_DAYS))
            ->delete();
    }

    /**
     * 计算当前账期 Vox 用量。
     *
     * 上游日明细覆盖账期起点时直接汇总；不覆盖时先用本地 ext_traffic_records
     * 补齐缺口（同一日期以上游本次采样为准）。只有本地与上游都无法覆盖账期
     * 起点时，才降级到 UTC 月用量并保留标记，避免跨月漏计或重复计。
     *
     * @return array{bytes:int, fallback_to_month:bool}
     */
    private function cycleUsage(
        int $providerId,
        int $userId,
        string $startDate,
        ?string $endDate,
        TrafficDTO $traffic,
    ): array {
        $upstream = $traffic->sumBetween($startDate, $endDate);
        if ($upstream !== null) {
            return ['bytes' => $upstream, 'fallback_to_month' => false];
        }

        $endExclusive = $endDate ?? '9999-12-31';
        $map = [];

        $local = ExtTrafficRecord::query()
            ->where('provider_id', $providerId)
            ->where('xboard_user_id', $userId)
            ->where('traffic_date', '>=', $startDate)
            ->where('traffic_date', '<', $endExclusive)
            ->get(['traffic_date', 'total_bytes']);

        foreach ($local as $row) {
            $date = substr((string) $row->getRawOriginal('traffic_date'), 0, 10);
            $map[$date] = (int) $row->total_bytes;
        }

        foreach ($traffic->daily as $row) {
            $date = (string) ($row['date'] ?? '');
            if ($date === '' || $date < $startDate || $date >= $endExclusive) {
                continue;
            }
            $map[$date] = (int) ($row['total_bytes'] ?? 0);
        }

        if ($map !== [] && min(array_keys($map)) <= $startDate) {
            return ['bytes' => array_sum($map), 'fallback_to_month' => false];
        }

        // 首次接入已跨月等无法还原的场景：保留降级标记，读取侧按估算值展示。
        return ['bytes' => (int) $traffic->month['total_bytes'], 'fallback_to_month' => true];
    }

    /**
     * 下发限额：Vox 当月已用 + 剩余额度（扣除安全余量）。
     */
    private function targetLimitGb(int $monthUsedBytes, int $remainingBytes): float
    {
        $allowance = (int) floor($remainingBytes * $this->providerService->trafficSafetyMargin());
        $limitBytes = $monthUsedBytes + $allowance;
        $gb = floor($limitBytes / self::VOX_GB_BYTES * 100) / 100;

        return max(self::MIN_LIMIT_GB, $gb);
    }

    /**
     * 避免每次采样都 PATCH 上游：收紧立即生效，放宽需超过 10%。
     */
    private function shouldUpdateLimit(int $providerId, int $userId, float $limitGb): bool
    {
        $previous = ExtTrafficSnapshot::query()
            ->where('provider_id', $providerId)
            ->where('xboard_user_id', $userId)
            ->whereNotNull('vox_traffic_limit_gb')
            ->latest('sampled_at')
            ->value('vox_traffic_limit_gb');

        if ($previous === null) {
            return true;
        }

        $previous = (float) $previous;

        if ($previous <= 0.0 && $limitGb <= 0.0) {
            return false;
        }

        if ($previous <= 0.0 || $limitGb <= 0.0) {
            return true;
        }

        if ($limitGb < $previous - 0.01) {
            return true;
        }

        return $limitGb > $previous * 1.10;
    }

    /**
     * @param list<array{date: string, up_bytes: int, down_bytes: int, total_bytes: int, locations: array}> $daily
     */
    private function storeDailyRecords(int $providerId, int $userId, string $externalId, array $daily): void
    {
        if ($daily === []) {
            return;
        }

        $now = now();
        $rows = [];

        foreach ($daily as $row) {
            $rows[] = [
                'provider_id' => $providerId,
                'xboard_user_id' => $userId,
                'external_id' => $externalId,
                'traffic_date' => $row['date'],
                'up_bytes' => $row['up_bytes'],
                'down_bytes' => $row['down_bytes'],
                'total_bytes' => $row['total_bytes'],
                'locations' => json_encode($row['locations'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        ExtTrafficRecord::query()->upsert(
            $rows,
            ['provider_id', 'xboard_user_id', 'traffic_date'],
            ['up_bytes', 'down_bytes', 'total_bytes', 'locations', 'updated_at']
        );
    }

    /**
     * 快照写入节流：状态变化立即写，否则至少间隔 SNAPSHOT_MIN_INTERVAL。
     */
    private function maybeSnapshot(
        ExtProvider $provider,
        User $user,
        ExtUserBinding $binding,
        int $quota,
        int $selfUsed,
        int $voxUsed,
        int $monthUsed,
        int $remaining,
        ?float $limitGb,
        string $action,
        int $startTs,
        ?int $endTs,
    ): void {
        // 用数据库侧时间比较，避免 PHP 时区与 DB 存储时区不一致导致的误判
        $recent = ExtTrafficSnapshot::query()
            ->where('provider_id', $provider->id)
            ->where('xboard_user_id', $user->id)
            ->where('sampled_at', '>=', now()->subSeconds(self::SNAPSHOT_MIN_INTERVAL))
            ->exists();

        if ($action === ExtTrafficSnapshot::ACTION_NOOP && $recent) {
            return;
        }

        ExtTrafficSnapshot::query()->create([
            'provider_id' => $provider->id,
            'xboard_user_id' => $user->id,
            'external_id' => $binding->external_id,
            'quota_bytes' => $quota,
            'self_used_bytes' => $selfUsed,
            'vox_used_bytes' => $voxUsed,
            'vox_month_used_bytes' => $monthUsed,
            'remaining_bytes' => $quota > 0 ? $remaining : 0,
            'vox_traffic_limit_gb' => $limitGb,
            'action' => $action,
            'cycle_started_at' => CarbonImmutable::createFromTimestampUTC($startTs),
            'cycle_ends_at' => $endTs !== null ? CarbonImmutable::createFromTimestampUTC($endTs) : null,
            'sampled_at' => now(),
        ]);
    }

    /**
     * @return array{0: int, 1: int|null} 账期起点/终点时间戳（UTC）
     */
    private function cycle(User $user): array
    {
        $startTs = $this->toTimestamp($user->last_reset_at)
            ?? $this->toTimestamp($user->created_at)
            ?? time();

        return [$startTs, $this->toTimestamp($user->next_reset_at)];
    }

    private function daysWindow(int $startTs): int
    {
        $days = (int) floor((time() - $startTs) / 86400) + 1;

        return max(1, min(90, $days));
    }

    private function toTimestamp(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function result(User $user, string $status, array $extra = []): array
    {
        return array_merge([
            'user_id' => (int) $user->id,
            'status' => $status,
        ], $extra);
    }
}
