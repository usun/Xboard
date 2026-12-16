<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Services\BillingMonitor;
use Plugin\ProviderBridge\Services\ProviderService;
use Throwable;

class CheckBillingCommand extends Command
{
    protected $signature = 'provider-bridge:check-billing';

    protected $description = '查询 Vox 余额与每日成本，余额不足时告警';

    public function handle(BillingMonitor $monitor): int
    {
        try {
            $summary = $monitor->check();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        } catch (Throwable $e) {
            $this->error('余额查询失败: ' . mb_substr($e->getMessage(), 0, 200));
            return 1;
        }

        $this->table(
            ['balance', 'available', 'daily_cost', 'days_left', 'active', 'level', 'currency'],
            [[
                $summary['balance_cents'],
                $summary['available_cents'],
                $summary['daily_cost_cents'],
                $summary['days_left'] ?? '-',
                $summary['active_accounts'],
                $summary['level'],
                $summary['currency'],
            ]]
        );

        if ($summary['level'] !== BillingMonitor::LEVEL_OK) {
            $this->warn('余额告警：请及时在 Vox 后台充值，否则活跃用户将被上游暂停。');
        }

        if ($summary['demo']) {
            $this->line('当前为演示模式（demo），注意并发用户与流量总额限制。');
        }

        $this->line('API 版本：' . ($summary['api_version'] ?? '尚未记录'));
        $this->line('计费周期：' . ($summary['billing_interval'] ?? '未知'));
        $this->line('已扣费至（UTC）：' . ($summary['charged_through'] ?? '未知'));
        if ($summary['trial'] !== []) {
            $this->line('演示额度与用量：' . json_encode($summary['trial'], JSON_UNESCAPED_UNICODE));
        }

        return 0;
    }
}
