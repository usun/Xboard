<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtSyncLogsTable extends Migration
{
    /**
     * 同步任务日志表：订单同步、用户状态同步、流量同步等。
     * error_message/context 不得包含密钥或配置正文。
     */
    public function up(): void
    {
        Schema::create('ext_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->string('task_type', 64)->comment('任务类型：order_sync/user_status/traffic_sync 等');
            $table->string('task_key', 191)->comment('幂等键，如 order:{id}:v{version}');
            $table->string('status', 32)->default('pending')->comment('pending/running/success/failed');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable()->comment('不得包含密钥或配置正文');
            $table->json('context')->nullable()->comment('脱敏后的上下文信息');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['task_type', 'task_key']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_sync_logs');
    }
}
