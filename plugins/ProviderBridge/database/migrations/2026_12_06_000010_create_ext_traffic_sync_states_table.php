<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtTrafficSyncStatesTable extends Migration
{
    public function up(): void
    {
        // 卸载后保留最近采样，避免重新安装时本账期额度被错误返还。
        if (Schema::hasTable('ext_traffic_sync_states')) {
            return;
        }

        Schema::create('ext_traffic_sync_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('provider_id');
            $table->unsignedBigInteger('xboard_user_id');
            $table->string('status', 16);
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->unsignedBigInteger('vox_used_bytes')->nullable();
            $table->unsignedBigInteger('vox_month_used_bytes')->nullable();
            $table->unsignedBigInteger('cycle_started_at')->nullable();
            $table->unsignedBigInteger('cycle_ends_at')->nullable();
            $table->boolean('cycle_fallback_to_month')->nullable();
            $table->timestamps();
            $table->unique(['provider_id', 'xboard_user_id']);
        });
    }

    public function down(): void
    {
        // 最近成功采样参与共享额度核算，卸载时保留。
    }
}
