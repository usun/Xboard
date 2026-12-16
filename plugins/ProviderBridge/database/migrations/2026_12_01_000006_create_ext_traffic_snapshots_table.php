<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtTrafficSnapshotsTable extends Migration
{
    /**
     * 统一流量账本快照：按 Xboard 套餐账期核算自有节点 + Vox 用量。
     * 只保存字节数与换算结果，不保存任何密钥或配置正文。
     */
    public function up(): void
    {
        // 卸载后保留账本表；重新安装时跳过重复建表。
        if (Schema::hasTable('ext_traffic_snapshots')) {
            return;
        }

        Schema::create('ext_traffic_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('ext_providers')->cascadeOnDelete();
            $table->unsignedBigInteger('xboard_user_id')->comment('Xboard 用户 ID（只读关联）');
            $table->string('external_id', 80);
            $table->unsignedBigInteger('quota_bytes')->default(0)->comment('套餐总额度（bytes），0 表示不限');
            $table->unsignedBigInteger('self_used_bytes')->default(0)->comment('本账期自有节点用量 u+d');
            $table->unsignedBigInteger('vox_used_bytes')->default(0)->comment('本账期 Vox 用量（按日明细汇总）');
            $table->unsignedBigInteger('vox_month_used_bytes')->default(0)->comment('Vox UTC 自然月用量');
            $table->unsignedBigInteger('remaining_bytes')->default(0)->comment('剩余可用流量（0 且 quota=0 表示不限）');
            $table->decimal('vox_traffic_limit_gb', 12, 2)->nullable()->comment('下发给 Vox 的月限额（GB，10^9 字节）');
            $table->string('action', 32)->default('noop')->comment('noop/limit_updated/suspended_exhausted/exhausted');
            $table->timestamp('cycle_started_at')->nullable()->comment('Xboard 账期开始');
            $table->timestamp('cycle_ends_at')->nullable()->comment('Xboard 账期结束（next_reset_at）');
            $table->timestamp('sampled_at')->nullable();
            $table->timestamps();

            $table->index(['provider_id', 'xboard_user_id', 'sampled_at'], 'ext_traffic_snapshots_user_time_idx');
            $table->index('sampled_at');
        });
    }

    public function down(): void
    {
        // 历史用量是额度核算凭据，插件卸载不得删除；保留表与数据。
    }
}
