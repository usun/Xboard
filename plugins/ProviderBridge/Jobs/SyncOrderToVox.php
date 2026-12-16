<?php

namespace Plugin\ProviderBridge\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Services\OrderSyncService;

/**
 * 订单同步队列任务。
 *
 * - Hook 中只 dispatch（不直接请求 Vox API）
 * - 只携带 order_id，执行时重新读取当前状态
 * - 幂等：可安全重复执行
 */
class SyncOrderToVox implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int> 重试退避（秒） */
    public array $backoff = [30, 120];

    public function __construct(public int $orderId)
    {
    }

    public function handle(OrderSyncService $service): void
    {
        if (!\Plugin\ProviderBridge\Services\PluginState::canRunBusinessJob()) {
            return;
        }

        $service->syncOrder($this->orderId);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProviderBridge SyncOrderToVox permanently failed', [
            'order_id' => $this->orderId,
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
