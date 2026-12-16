<?php

namespace Plugin\ProviderBridge\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Services\BillingMonitor;

/**
 * 上游余额检查任务（定时任务与 partner.* Webhook 使用）。
 */
class CheckVoxBilling implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int> 重试退避（秒） */
    public array $backoff = [60, 300];

    public function handle(BillingMonitor $monitor): void
    {
        if (!\Plugin\ProviderBridge\Services\PluginState::canRunBusinessJob()) {
            return;
        }

        $monitor->check();
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProviderBridge CheckVoxBilling permanently failed', [
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
