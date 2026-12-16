<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 解除账本表对 ext_providers 的外键依赖。
 *
 * 插件卸载会回滚迁移；供应商配置表属于可重建配置，而流量账本属于必须保留的
 * 历史数据。若账本仍带级联外键，删除 ext_providers 时会一并删除历史用量，
 * 导致卸载后本账期额度被返还。移除外键后，账本只保留 provider_id 数值，
 * 供应商表可独立回滚，历史账本不受影响。
 */
class PreserveLedgerHistory extends Migration
{
    public function up(): void
    {
        // SQLite 不支持直接删除外键；测试环境按新建表结构运行，无需处理。
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        foreach (['ext_traffic_snapshots', 'ext_traffic_records'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            try {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropForeign(['provider_id']);
                });
            } catch (\Throwable) {
                // 重复安装或外键已被移除时保持幂等。
            }
        }
    }

    public function down(): void
    {
        // 不回滚外键：历史账本可能包含已删除供应商的用量，重新加外键会失败，
        // 也会破坏“卸载不删除历史账本”的约束。
    }
}
