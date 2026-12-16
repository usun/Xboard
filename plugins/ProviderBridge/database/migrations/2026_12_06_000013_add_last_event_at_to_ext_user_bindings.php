<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 记录绑定最近处理过的上游事件发生时间，用于 Webhook 乱序保护。
 *
 * 上游事件带 created 时间；同一用户较旧的事件到达更晚时，不得覆盖
 * 已处理的新状态（例如旧 user.suspended 覆盖新 user.resumed）。
 */
class AddLastEventAtToExtUserBindings extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ext_user_bindings') || Schema::hasColumn('ext_user_bindings', 'last_event_at')) {
            return;
        }

        Schema::table('ext_user_bindings', function (Blueprint $table) {
            $table->timestamp('last_event_at')->nullable()->comment('最近处理的上游事件发生时间（UTC）');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('ext_user_bindings') || !Schema::hasColumn('ext_user_bindings', 'last_event_at')) {
            return;
        }

        Schema::table('ext_user_bindings', function (Blueprint $table) {
            $table->dropColumn('last_event_at');
        });
    }
}
