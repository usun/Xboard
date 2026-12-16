<?php

namespace Plugin\ProviderBridge\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Services\PluginState;
use Throwable;

/**
 * 管理端手动触发全量权益对账。
 *
 * 复用命令中的幂等逻辑，不在控制器内单独实现一套撤权/恢复流程。
 */
class ReconcileEntitlements implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function handle(): void
    {
        if (!PluginState::isEnabled()) {
            return;
        }

        Artisan::call('provider-bridge:reconcile-entitlements');
    }

    public function failed(Throwable $e): void
    {
        Log::error('ProviderBridge ReconcileEntitlements permanently failed', [
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
