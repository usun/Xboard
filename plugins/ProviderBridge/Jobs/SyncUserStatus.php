<?php

namespace Plugin\ProviderBridge\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Services\StateReconciler;

/**
 * 单用户状态同步任务：按 Xboard 当前权益（可选校验剩余额度）修正上游用户。
 */
class SyncUserStatus implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int> 重试退避（秒） */
    public array $backoff = [30, 120];

    public function __construct(
        public int $xboardUserId,
        public bool $requireTraffic = false,
    ) {
    }

    public function handle(StateReconciler $reconciler): void
    {
        if (!\Plugin\ProviderBridge\Services\PluginState::canRunBusinessJob()) {
            return;
        }

        $reconciler->reconcileUser($this->xboardUserId, $this->requireTraffic);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProviderBridge SyncUserStatus permanently failed', [
            'user_id' => $this->xboardUserId,
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
