<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\StatUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtTrafficRecord;
use Plugin\ProviderBridge\Models\ExtTrafficSnapshot;
use Plugin\ProviderBridge\Models\ExtTrafficSyncState;
use Plugin\ProviderBridge\Models\ExtUserBinding;

/** 用户侧只读投影，不调用上游，不执行额度调整，也不改写原生计数器。 */
class TrafficReadService
{
    public function forUser(User $user, int $days = 30, string $source = 'all'): array
    {
        return $this->report($user, $days, $source);
    }

    /** 内部投影保留来源；用户侧按已有账单日期归并，不重分配日汇总中的字节。 */
    private function report(User $user, int $days, string $source, bool $unifiedDates = false): array
    {
        $days = max(1, min(90, $days));
        $records = [];
        $ranges = [];
        $billingEnd = CarbonImmutable::now(config('app.timezone', 'Asia/Shanghai'))->addDay()->toDateString();
        foreach (['native' => config('app.timezone', 'Asia/Shanghai'), 'vox' => 'UTC'] as $key => $timezone) {
            if ($source !== 'all' && $source !== $key) continue;
            $end = $unifiedDates ? CarbonImmutable::parse($billingEnd, $timezone)->startOfDay()
                : CarbonImmutable::now($timezone)->startOfDay()->addDay();
            $start = $end->subDays($days);
            $ranges[$key] = [
                'timezone' => $timezone, 'start_date' => $start->toDateString(),
                'end_date' => $end->subDay()->toDateString(),
            ];
            if ($key === 'native') {
                $rows = StatUser::query()->where('user_id', $user->id)->where('record_type', 'd')
                    ->where('record_at', '>=', $start->timestamp)->where('record_at', '<', $end->timestamp)
                    ->orderBy('record_at')->get(['id', 'record_at', 'u', 'd', 'server_rate']);
                foreach ($rows as $row) {
                    // StatUserJob 已应用倍率；零倍率也保留，不尝试除回原始量。
                    $records[] = $this->record('native-' . $row->id, $key,
                        CarbonImmutable::createFromTimestampUTC((int) $row->record_at)->setTimezone($timezone)->toDateString(),
                        $timezone, (int) $row->u, (int) $row->d, (int) $row->u + (int) $row->d,
                        (float) $row->server_rate);
                }
            } else {
                $rows = ExtTrafficRecord::query()->where('xboard_user_id', $user->id)
                    ->whereIn('provider_id', $this->providerIds())
                    ->where('traffic_date', '>=', $start->toDateString())
                    ->where('traffic_date', '<', $end->toDateString())->orderBy('traffic_date')->get();
                foreach ($rows as $row) {
                    // DATE 是 UTC 记账标签，不能序列化成应用时区午夜后再转回日期。
                    $records[] = $this->record('vox-' . $row->id, $key,
                        substr((string) $row->getRawOriginal('traffic_date'), 0, 10), $timezone,
                        (int) $row->up_bytes, (int) $row->down_bytes, (int) $row->total_bytes, 1.0);
                }
            }
        }

        usort($records, static fn ($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp($a['id'], $b['id']));
        $trend = [];
        $totals = [];
        foreach ($ranges as $key => $range) {
            $daily = [];
            $totals[$key] = ['u' => 0, 'd' => 0, 'total_bytes' => 0, 'record_count' => 0];
            foreach ($records as $record) {
                if ($record['source'] !== $key) continue;
                $date = $record['date'];
                $daily[$date] = ($daily[$date] ?? 0) + $record['total_bytes'];
                foreach (['u', 'd', 'total_bytes'] as $field) $totals[$key][$field] += $record[$field];
                $totals[$key]['record_count']++;
            }
            $points = [];
            $start = CarbonImmutable::parse($range['start_date'], $range['timezone']);
            for ($i = 0; $i < $days; $i++) {
                $date = $start->addDays($i)->toDateString();
                // 没有历史的日期返回 null，不能把未采集的数据伪装成零用量。
                $points[] = ['date' => $date, 'total_bytes' => $daily[$date] ?? null];
            }
            $trend[] = ['source' => $key, 'timezone' => $range['timezone'], 'points' => $points];
        }

        return [
            'days' => $days, 'source' => $source, 'billing_applied' => true,
            'ranges' => $ranges, 'records' => $records, 'trend' => $trend,
            'period_totals' => $totals, 'summary' => $this->summary($user),
        ];
    }

    /** 用户 API 白名单：仅输出平台总量，来源、倍率与供应商同步细节留在内部。 */
    public function forCustomer(User $user, int $days = 30): array
    {
        $report = $this->report($user, $days, 'all', true);
        $daily = [];
        foreach ($report['records'] as $record) {
            $date = $record['date'];
            $daily[$date] ??= ['date' => $date, 'u' => 0, 'd' => 0, 'total_bytes' => 0];
            foreach (['u', 'd', 'total_bytes'] as $field) $daily[$date][$field] += $record[$field];
        }
        krsort($daily);
        $total = ['u' => 0, 'd' => 0, 'total_bytes' => 0, 'record_count' => count($daily)];
        foreach ($daily as $record) {
            foreach (['u', 'd', 'total_bytes'] as $field) $total[$field] += $record[$field];
        }
        $range = $report['ranges']['native'];
        $trend = [];
        $start = CarbonImmutable::parse($range['start_date']);
        for ($i = 0; $i < $report['days']; $i++) {
            $date = $start->addDays($i)->toDateString();
            $trend[] = ['date' => $date, 'total_bytes' => $daily[$date]['total_bytes'] ?? null];
        }

        return [
            'days' => $report['days'], 'billing_applied' => true,
            'range' => ['start_date' => $range['start_date'], 'end_date' => $range['end_date'], 'basis' => 'billing_date'],
            'records' => array_values($daily), 'trend' => $trend, 'period_total' => $total,
            'summary' => $this->customerSummary($report['summary']),
        ];
    }

    public function summaryForCustomer(User $user): array
    {
        return $this->customerSummary($this->summary($user));
    }

    private function customerSummary(array $summary): array
    {
        $statuses = array_column($summary['sync'], 'status');
        $times = array_column($summary['sync'], 'last_success_at');
        $updatedAt = null;
        if ($times !== [] && !in_array(null, $times, true)) {
            usort($times, static fn ($a, $b) => strtotime($a) <=> strtotime($b));
            $updatedAt = $times[0];
        }
        $delayed = array_intersect($statuses, ['failed', 'stale', 'legacy']) !== [];

        return [
            'quota_bytes' => $summary['quota_bytes'], 'unlimited' => $summary['unlimited'],
            'total_used_bytes' => $summary['total_used_bytes'], 'remaining_bytes' => $summary['remaining_bytes'],
            'available' => $summary['available'],
            'accuracy' => in_array($summary['basis'], ['utc_month_fallback', 'legacy_snapshot'], true) ? 'estimated' : 'standard',
            'status' => !$summary['available'] ? 'pending' : ($delayed ? 'delayed' : 'success'),
            'updated_at' => $updatedAt,
        ];
    }

    /** 当前账期摘要独立于历史筛选，使用当前原生计数和同账期最后一次成功的 Vox 采样。 */
    public function summary(User $user): array
    {
        [$start, $end] = $this->cycle($user);
        $quota = (int) ($user->transfer_enable ?? 0);
        $selfUsed = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        $voxUsed = 0;
        $available = true;
        $fallback = false;
        $legacy = false;
        $sync = [];
        foreach ($this->providerIds() as $providerId) {
            $binding = ExtUserBinding::query()->where('provider_id', $providerId)->where('xboard_user_id', $user->id)->first();
            $state = ExtTrafficSyncState::query()->where('provider_id', $providerId)->where('xboard_user_id', $user->id)->first();
            $snapshot = ExtTrafficSnapshot::query()->where('provider_id', $providerId)->where('xboard_user_id', $user->id)
                ->latest('sampled_at')->latest('id')->first();
            $hasHistory = $snapshot || $state || ExtTrafficRecord::query()->where('provider_id', $providerId)
                ->where('xboard_user_id', $user->id)->exists();
            if (!$binding && !$hasHistory) continue;

            $sampleTime = $state?->succeeded_at ?? $snapshot?->sampled_at;
            $isLegacy = !$state?->succeeded_at && $snapshot !== null;
            $sameCycle = $state?->succeeded_at
                ? $state->cycle_started_at === $start && $state->cycle_ends_at === $end
                : $snapshot !== null && $snapshot->cycle_started_at?->timestamp === $start
                    && $snapshot->cycle_ends_at?->timestamp === $end;
            if ($sameCycle) {
                $voxUsed += (int) ($state?->succeeded_at ? $state->vox_used_bytes : $snapshot->vox_used_bytes);
                $fallback = $fallback || (bool) $state?->cycle_fallback_to_month;
                $legacy = $legacy || $isLegacy;
            } else {
                // 重置后旧快照不可作为新账期用量，也不能把未同步理解成零。
                $available = false;
            }
            $status = $state?->status === 'failed' ? 'failed'
                : ($sampleTime === null ? 'never_synced'
                    : ($sampleTime->timestamp < time() - 900 ? 'stale' : ($isLegacy ? 'legacy' : 'success')));
            $sync[] = [
                'source' => 'vox', 'status' => $status,
                'last_success_at' => $sampleTime?->toIso8601String(),
                'last_attempt_at' => $state?->attempted_at?->toIso8601String(),
                'current_cycle' => $sameCycle, 'legacy_sample' => $isLegacy,
            ];
        }

        $total = $available ? $selfUsed + $voxUsed : null;
        return [
            'quota_bytes' => $quota, 'unlimited' => $quota <= 0,
            'self_used_bytes' => $selfUsed, 'vox_used_bytes' => $available ? $voxUsed : null,
            'total_used_bytes' => $total,
            'remaining_bytes' => $available && $quota > 0 ? max(0, $quota - $total) : null,
            'available' => $available,
            'basis' => !$available ? 'pending_cycle_sync' : ($fallback ? 'utc_month_fallback' : ($legacy ? 'legacy_snapshot' : 'cycle')),
            'cycle_started_at' => $start, 'cycle_ends_at' => $end, 'sync' => $sync,
        ];
    }

    private function providerIds(): array
    {
        return ExtProvider::query()->where('code', 'vox')->pluck('id')->all();
    }

    private function record(string $id, string $source, string $date, string $timezone, int $up, int $down, int $total, float $rate): array
    {
        return [
            'id' => $id, 'source' => $source, 'date' => $date, 'timezone' => $timezone,
            'u' => $up, 'd' => $down, 'total_bytes' => $total, 'server_rate' => $rate,
        ];
    }

    private function cycle(User $user): array
    {
        $timestamp = static fn ($value) => $value instanceof \DateTimeInterface ? $value->getTimestamp()
            : (is_numeric($value) ? (int) $value : null);
        return [
            $timestamp($user->last_reset_at) ?? $timestamp($user->created_at) ?? time(),
            $timestamp($user->next_reset_at),
        ];
    }
}
