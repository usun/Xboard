<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class StatusCommand extends Command
{
    protected $signature = 'provider-bridge:status';

    protected $description = '检查 ProviderBridge 插件状态与 ext_ 表是否就绪';

    public function handle(): int
    {
        $this->info('ProviderBridge 状态检查');

        $tables = [
            'ext_providers',
            'ext_user_bindings',
            'ext_plan_mappings',
            'ext_provider_locations',
            'ext_sync_logs',
            'ext_traffic_snapshots',
            'ext_traffic_records',
            'ext_webhook_events',
        ];

        foreach ($tables as $table) {
            $exists = Schema::hasTable($table);
            $status = $exists ? '<info>存在</info>' : '<comment>缺失</comment>';
            $this->line(sprintf('  %-24s %s', $table, $status));
        }

        $this->newLine();
        $this->info('检查完成。');

        return 0;
    }
}
