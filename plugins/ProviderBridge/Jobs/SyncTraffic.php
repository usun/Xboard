<?php

namespace Plugin\ProviderBridge\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Services\TrafficManager;

/**
 * 单用户流量采样与额度核算任务。
 *
 * 幂等：只读取上游当前用量并回写限额，重复执行不会重复扣减。
 */
class SyncTraffic implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int> 重试退避（秒） */
    public array $backoff = [60, 300];

    public function __construct(public int $xboardUserId)
    {
    }

    public function handle(TrafficManager $manager): void
    {
        if (!\Plugin\ProviderBridge\Services\PluginState::canRunBusinessJob()) {
            return;
        }

        $user = User::query()->find($this->xboardUserId);

        if (!$user) {
            return;
        }

        $manager->syncUser($user);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProviderBridge SyncTraffic permanently failed', [
            'user_id' => $this->xboardUserId,
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
