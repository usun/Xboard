<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtTrafficSnapshot;
use Plugin\ProviderBridge\Models\ExtTrafficSyncState;

/**
 * 共享额度核算（只读本地数据，不调用上游）。
 *
 * U_total = U_self + U_vox，R = max(0, L - U_total)
 * - L 取 Xboard 用户 transfer_enable；<= 0 与原生 UserService::isAvailable 一致，
 *   表示用户不可用，而不是“不限流量”。
 * - U_self 取 Xboard 原生 u + d。
 * - U_vox 优先取同一账期内的新鲜快照，其次取同一账期的最后成功采样状态；
 *   账期不一致时说明用户已重置，新账期用量从 0 开始，不能复用旧快照。
 *
 * 该服务用于权益判断、节点授权过滤和单用户对账；TrafficManager 仍以实时上游
 * 采样为准，并在采样失败时由本服务提供最近有效口径。
 */
class SharedQuotaService
{
    /** 账本快照有效期（秒）；超过后回退到同步状态 */
    public const SNAPSHOT_FRESH_SECONDS = 1800;

    /**
     * 汇总用户当前账期的共享额度。
     *
     * @return array{
     *     quota:int, self_used:int, vox_used:int, total_used:int|null,
     *     remaining:int, available:bool, cycle_started_at:int,
     *     cycle_ends_at:int|null, sources:list<array{provider_id:int, bytes:int, source:string}>
     * }
     */
    public function usage(User $user, ?int $providerId = null): array
    {
        $quota = max(0, (int) ($user->transfer_enable ?? 0));
        $selfUsed = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        [$startTs, $endTs] = $this->cycle($user);

        $voxUsed = 0;
        $sources = [];
        foreach ($this->providerIds($providerId) as $id) {
            $sample = $this->voxUsage($id, (int) $user->id, $startTs, $endTs);
            $voxUsed += $sample['bytes'];
            $sources[] = ['provider_id' => $id] + $sample;
        }

        $available = $quota > 0;
        $totalUsed = $available ? $selfUsed + $voxUsed : null;

        return [
            'quota' => $quota,
            'self_used' => $selfUsed,
            'vox_used' => $voxUsed,
            'total_used' => $totalUsed,
            'remaining' => $available ? max(0, $quota - $totalUsed) : 0,
            'available' => $available,
            'cycle_started_at' => $startTs,
            'cycle_ends_at' => $endTs,
            'sources' => $sources,
        ];
    }

    /**
     * 是否仍有共享额度。transfer_enable <= 0 与原生可用性判断一致，视为不可用。
     */
    public function hasRemaining(User $user, ?int $providerId = null): bool
    {
        $usage = $this->usage($user, $providerId);

        return $usage['available'] && $usage['remaining'] > 0;
    }

    /**
     * 批量找出共享额度已耗尽的用户 ID（供 server.users.get 过滤自建节点授权）。
     *
     * 使用批量查询避免按用户逐条访问数据库；无供应商时直接返回空数组，
     * 纯自建用户仍由原生节点授权逻辑处理。
     *
     * @param list<int> $userIds
     * @return list<int>
     */
    public function exhaustedUserIds(array $userIds, ?int $providerId = null): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }

        $providerIds = $this->providerIds($providerId);
        if ($providerIds === []) {
            return [];
        }

        $users = User::query()
            ->whereIn('id', $userIds)
            ->get(['id', 'transfer_enable', 'u', 'd', 'last_reset_at', 'next_reset_at', 'created_at']);
        if ($users->isEmpty()) {
            return [];
        }

        $states = ExtTrafficSyncState::query()
            ->whereIn('provider_id', $providerIds)
            ->whereIn('xboard_user_id', $userIds)
            ->get()
            ->keyBy(fn (ExtTrafficSyncState $state) => $state->provider_id . ':' . $state->xboard_user_id);

        $snapshots = ExtTrafficSnapshot::query()
            ->whereIn('provider_id', $providerIds)
            ->whereIn('xboard_user_id', $userIds)
            ->where('sampled_at', '>=', now()->subSeconds(self::SNAPSHOT_FRESH_SECONDS))
            ->orderByDesc('sampled_at')
            ->orderByDesc('id')
            ->get();

        $latestSnapshots = [];
        foreach ($snapshots as $snapshot) {
            $key = $snapshot->provider_id . ':' . $snapshot->xboard_user_id;
            // 已按采样时间倒序，只保留每个用户/供应商的最新一条。
            $latestSnapshots[$key] ??= $snapshot;
        }

        $exhausted = [];
        foreach ($users as $user) {
            $quota = max(0, (int) ($user->transfer_enable ?? 0));
            if ($quota <= 0) {
                $exhausted[] = (int) $user->id;
                continue;
            }

            [$startTs, $endTs] = $this->cycle($user);
            $voxUsed = 0;
            foreach ($providerIds as $id) {
                $key = $id . ':' . $user->id;
                $voxUsed += $this->sampleBytes($latestSnapshots[$key] ?? null, $states->get($key), $startTs, $endTs);
            }

            $selfUsed = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
            if ($selfUsed + $voxUsed >= $quota) {
                $exhausted[] = (int) $user->id;
            }
        }

        return $exhausted;
    }

    /**
     * @return array{bytes:int, source:string}
     */
    private function voxUsage(int $providerId, int $userId, int $startTs, ?int $endTs): array
    {
        $snapshot = ExtTrafficSnapshot::query()
            ->where('provider_id', $providerId)
            ->where('xboard_user_id', $userId)
            ->where('sampled_at', '>=', now()->subSeconds(self::SNAPSHOT_FRESH_SECONDS))
            ->latest('sampled_at')
            ->latest('id')
            ->first();

        $state = ExtTrafficSyncState::query()
            ->where('provider_id', $providerId)
            ->where('xboard_user_id', $userId)
            ->first();

        $source = $this->sampleSource($snapshot, $state, $startTs, $endTs);
        $bytes = $this->sampleBytes($snapshot, $state, $startTs, $endTs);

        return ['bytes' => $bytes, 'source' => $source];
    }

    private function sampleBytes(?ExtTrafficSnapshot $snapshot, ?ExtTrafficSyncState $state, int $startTs, ?int $endTs): int
    {
        if ($snapshot && $this->snapshotMatchesCycle($snapshot, $startTs, $endTs)) {
            return (int) $snapshot->vox_used_bytes;
        }

        if ($state && $this->stateMatchesCycle($state, $startTs, $endTs)) {
            return (int) $state->vox_used_bytes;
        }

        return 0;
    }

    private function sampleSource(?ExtTrafficSnapshot $snapshot, ?ExtTrafficSyncState $state, int $startTs, ?int $endTs): string
    {
        if ($snapshot && $this->snapshotMatchesCycle($snapshot, $startTs, $endTs)) {
            return 'snapshot';
        }

        if ($state && $this->stateMatchesCycle($state, $startTs, $endTs)) {
            return 'sync_state';
        }

        return 'none';
    }

    private function snapshotMatchesCycle(ExtTrafficSnapshot $snapshot, int $startTs, ?int $endTs): bool
    {
        // 快照账期以 UTC 墙钟写入；直接比较 Carbon 会受 app.timezone 影响而错位，
        // 因此统一还原为 UTC 字符串比较，兼容历史数据。
        return $this->rawMatchesTimestamp($snapshot->getRawOriginal('cycle_started_at'), $startTs)
            && $this->rawMatchesTimestamp($snapshot->getRawOriginal('cycle_ends_at'), $endTs);
    }

    private function rawMatchesTimestamp(mixed $raw, ?int $expectedTs): bool
    {
        if ($expectedTs === null) {
            return $raw === null || $raw === '';
        }

        if ($raw === null || $raw === '') {
            return false;
        }

        $expected = CarbonImmutable::createFromTimestampUTC($expectedTs)->format('Y-m-d H:i:s');

        return substr((string) $raw, 0, 19) === $expected;
    }

    private function stateMatchesCycle(ExtTrafficSyncState $state, int $startTs, ?int $endTs): bool
    {
        if ($state->succeeded_at === null) {
            return false;
        }

        return $state->cycle_started_at === $startTs
            && $state->cycle_ends_at === $endTs;
    }

    /**
     * @return list<int>
     */
    private function providerIds(?int $providerId): array
    {
        if ($providerId !== null) {
            return [$providerId];
        }

        return ExtProvider::query()->where('code', ProviderService::VOX_CODE)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array{0:int, 1:int|null} 账期起点/终点时间戳（UTC）
     */
    public function cycle(User $user): array
    {
        $startTs = $this->toTimestamp($user->last_reset_at)
            ?? $this->toTimestamp($user->created_at)
            ?? time();

        return [$startTs, $this->toTimestamp($user->next_reset_at)];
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
}
