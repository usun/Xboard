<?php

namespace Plugin\ProviderBridge\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Services\LocationManager;
use Plugin\ProviderBridge\Services\ProviderService;

/**
 * 地区同步任务（location.endpoint_changed 事件与定时任务使用）。
 *
 * 幂等：按 (provider_id, location_id) upsert，且不覆盖管理员的可售开关。
 */
class SyncLocations implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int> 重试退避（秒） */
    public array $backoff = [60, 300];

    public function handle(ProviderService $providerService): void
    {
        if (!\Plugin\ProviderBridge\Services\PluginState::canRunBusinessJob()) {
            return;
        }

        $provider = $providerService->getVoxProvider();
        (new LocationManager($providerService->getVoxClient(), $provider))->sync();
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProviderBridge SyncLocations permanently failed', [
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
