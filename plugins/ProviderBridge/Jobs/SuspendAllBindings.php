<?php

namespace Plugin\ProviderBridge\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Services\AccountManager;
use Plugin\ProviderBridge\Services\ProviderService;
use Throwable;

/**
 * 插件停用收尾：暂停所有仍处于 active 的上游绑定。
 *
 * 该任务允许在插件停用后执行（不检查 PluginState::isEnabled），因为停用
 * 本地开关不等于远端已撤权；执行失败只记录日志，不影响管理端停用操作。
 */
class SuspendAllBindings implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int> 重试退避（秒） */
    public array $backoff = [60, 300, 900];

    public function handle(ProviderService $providerService): void
    {
        try {
            $provider = $providerService->getStoredVoxProvider();
            $client = $providerService->getVoxClientForProvider($provider);
        } catch (Throwable $e) {
            Log::warning('ProviderBridge 停用收尾跳过：供应商未配置', [
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);
            return;
        }

        $account = new AccountManager($client, $provider);
        $suspended = 0;
        $failed = 0;

        ExtUserBinding::query()
            ->where('provider_id', $provider->id)
            ->where('status', ExtUserBinding::STATUS_ACTIVE)
            ->orderBy('id')
            ->chunkById(100, function ($bindings) use ($account, &$suspended, &$failed) {
                foreach ($bindings as $binding) {
                    try {
                        $account->suspendEntitlement($binding);
                        $suspended++;
                    } catch (Throwable $e) {
                        $failed++;
                        Log::warning('ProviderBridge 停用收尾暂停失败', [
                            'binding_id' => $binding->id,
                            'user_id' => $binding->xboard_user_id,
                            'error' => mb_substr($e->getMessage(), 0, 200),
                        ]);
                    }
                }
            });

        Log::info('ProviderBridge 停用收尾完成', [
            'suspended' => $suspended,
            'failed' => $failed,
        ]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('ProviderBridge SuspendAllBindings permanently failed', [
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
