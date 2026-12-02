<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtWebhookEventsTable extends Migration
{
    /**
     * Vox Webhook 事件表：按供应商事件 ID 去重，支持异步处理与重试。
     * payload 只包含事件数据，不含 API Key / Webhook Secret / 用户私钥。
     */
    public function up(): void
    {
        Schema::create('ext_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('ext_providers')->cascadeOnDelete();
            $table->string('event_id', 191)->comment('供应商事件 ID（X-Vox-Event-Id）');
            $table->string('event_type', 64)->comment('如 user.suspended / partner.low_balance');
            $table->string('status', 32)->default('pending')->comment('pending/processing/processed/ignored/failed');
            $table->json('payload')->nullable()->comment('已验签的原始事件体');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider_id', 'event_id'], 'ext_webhook_events_event_unique');
            $table->index(['event_type', 'status']);
            $table->index('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_webhook_events');
    }
}
