<?php

namespace Plugin\ProviderBridge\Services;

use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Models\ExtSyncLog;

/**
 * 上游余额与成本监控（PROJECT_SPEC 8 / 13.1）。
 *
 * 只记录余额等级与费用摘要，不涉及任何密钥。
 */
class BillingMonitor
{
    /** 剩余天数 <= 该值时告警（天） */
    public const LOW_DAYS_THRESHOLD = 3;

    public const LEVEL_OK = 'ok';
    public const LEVEL_LOW = 'low';
    public const LEVEL_EXHAUSTED = 'exhausted';

    public function __construct(private readonly ProviderService $providerService)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function check(): array
    {
        $client = $this->providerService->getVoxClient();
        $billing = $client->getBilling();

        $summary = [
            'billing_mode' => $billing['billing_mode'] ?? null,
            'balance_cents' => (int) ($billing['balance_cents'] ?? 0),
            'available_cents' => (int) ($billing['available_cents'] ?? 0),
            'currency' => (string) ($billing['currency'] ?? 'USD'),
            'daily_cost_cents' => (int) ($billing['daily_cost_cents'] ?? 0),
            'days_left' => isset($billing['days_left']) ? (int) $billing['days_left'] : null,
            'active_accounts' => (int) ($billing['active_accounts'] ?? 0),
            'suspended_for_balance' => (bool) ($billing['suspended_for_balance'] ?? false),
            'demo' => (bool) ($billing['demo'] ?? false),
        ];

        $summary['level'] = $this->level($summary);

        try {
            ExtSyncLog::query()->create([
                'task_type' => 'billing',
                'task_key' => 'billing:' . now()->format('Y-m-d H:i'),
                'status' => 'success',
                'attempts' => 1,
                'context' => $summary,
                'started_at' => now(),
                'finished_at' => now(),
            ]);
        } catch (\Throwable) {
            // 审计失败不影响监控结果
        }

        if ($summary['level'] !== self::LEVEL_OK) {
            Log::warning('ProviderBridge Vox balance alert', $summary);
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function level(array $summary): string
    {
        if ($summary['suspended_for_balance'] || (int) $summary['available_cents'] <= 0) {
            return self::LEVEL_EXHAUSTED;
        }

        if ($summary['days_left'] !== null && (int) $summary['days_left'] <= self::LOW_DAYS_THRESHOLD) {
            return self::LEVEL_LOW;
        }

        return self::LEVEL_OK;
    }
}
