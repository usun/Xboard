<?php

namespace Plugin\ProviderBridge\Services;

use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Models\ExtSyncLog;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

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

        $summary = self::summarize($billing, $client->versionInfo());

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
            Log::warning('ProviderBridge Vox 余额告警', $summary);
        }

        return $summary;
    }

    /**
     * 只保留公开账单字段；trial 结构未在 OpenAPI 完整定义，保留其数值层级而不猜测字段名。
     */
    public static function summarize(array $billing, array $versionInfo = []): array
    {
        return [
            'compatibility_baseline' => VoxClient::COMPATIBILITY_BASELINE,
            'api_version' => $versionInfo['api_version'] ?? null,
            'api_version_checked_at' => $versionInfo['api_version_checked_at'] ?? null,
            'billing_mode' => $billing['billing_mode'] ?? null,
            'billing_interval' => $billing['billing_interval'] ?? null,
            'charged_through' => $billing['charged_through'] ?? null,
            'balance_cents' => (int) ($billing['balance_cents'] ?? 0),
            'available_cents' => (int) ($billing['available_cents'] ?? 0),
            'last_topup_cents' => isset($billing['last_topup_cents']) ? (int) $billing['last_topup_cents'] : null,
            'overdraft_cents' => isset($billing['overdraft_cents']) ? (int) $billing['overdraft_cents'] : null,
            'overdraft_pct' => isset($billing['overdraft_pct']) ? (float) $billing['overdraft_pct'] : null,
            'currency' => (string) ($billing['currency'] ?? 'USD'),
            'daily_cost_cents' => (int) ($billing['daily_cost_cents'] ?? 0),
            'days_left' => isset($billing['days_left']) ? (int) $billing['days_left'] : null,
            'active_accounts' => (int) ($billing['active_accounts'] ?? 0),
            'suspended_for_balance' => (bool) ($billing['suspended_for_balance'] ?? false),
            'demo' => isset($billing['demo']) ? (bool) $billing['demo'] : null,
            'can_activate' => isset($billing['can_activate']) ? (bool) $billing['can_activate'] : null,
            'trial' => self::trialNumbers($billing['trial'] ?? []),
        ];
    }

    private static function trialNumbers(mixed $value, int $depth = 0): array
    {
        if (!is_array($value) || $depth > 3) {
            return [];
        }
        $result = [];
        foreach (array_slice($value, 0, 50, true) as $key => $item) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/i', $key)
                || preg_match('/secret|token|password|private|credential|api_key/i', $key)) {
                continue;
            }
            if (is_int($item) || is_float($item) || is_bool($item) || $item === null) {
                $result[$key] = $item;
            } elseif (is_array($item)) {
                $result[$key] = self::trialNumbers($item, $depth + 1);
            }
        }
        return $result;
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
