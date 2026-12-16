<?php

namespace Plugin\ProviderBridge\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Services\WebhookHandler;

/**
 * Webhook 异步处理任务。
 *
 * 事件已按唯一约束去重；这里负责以当前上游/本地状态为准执行动作，失败可重试。
 */
class ProcessVoxWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /** @var array<int> 重试退避（秒） */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $eventId)
    {
    }

    public function handle(WebhookHandler $handler): void
    {
        // 插件停用后不执行业务动作，事件保持待处理，重新启用后由积压扫描补派。
        if (!\Plugin\ProviderBridge\Services\PluginState::isEnabled()) {
            return;
        }

        $handler->process($this->eventId);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProviderBridge ProcessVoxWebhook permanently failed', [
            'event_id' => $this->eventId,
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
