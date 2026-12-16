<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Jobs\ProcessVoxWebhook;
use Plugin\ProviderBridge\Models\ExtWebhookEvent;
use Plugin\ProviderBridge\Services\PluginState;
use Plugin\ProviderBridge\Services\ProviderService;

/**
 * 补派 Webhook 积压事件。
 *
 * 队列驱动异常、插件停用期间或处理中任务丢失时，事件会长期停留在
 * pending/processing；失败事件在重试次数内也应重新尝试。此命令只重新派发
 * 队列任务，实际处理仍以当前上游/本地状态为准（幂等）。
 */
class ScanWebhookBacklogCommand extends Command
{
    protected $signature = 'provider-bridge:scan-webhook-backlog
        {--minutes= : pending/processing 超时阈值（分钟），默认读取插件配置}
        {--limit=200 : 单次最多补派数量}';

    protected $description = '补派超时未处理或失败的 Vox Webhook 事件';

    /** 失败事件最多补派次数，避免永久失败事件无限重试。 */
    private const MAX_FAILED_ATTEMPTS = 20;

    public function handle(ProviderService $providerService): int
    {
        if (!PluginState::canRunBusinessJob()) {
            $this->warn('插件或 Vox 供应商未启用，跳过 Webhook 积压扫描');

            return 0;
        }

        try {
            $provider = $providerService->getVoxProvider();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $minutes = $this->option('minutes');
        $minutes = $minutes !== null
            ? (int) $minutes
            : (int) $providerService->config('webhook_backlog_timeout_minutes', 10);
        $minutes = max(1, min(1440, $minutes));

        $limit = max(1, min(1000, (int) $this->option('limit')));
        $threshold = now()->subMinutes($minutes);

        $events = ExtWebhookEvent::query()
            ->where('provider_id', $provider->id)
            ->where(function ($query) use ($threshold) {
                $query->where(function ($pending) use ($threshold) {
                    $pending->where('status', ExtWebhookEvent::STATUS_PENDING)
                        ->where('received_at', '<=', $threshold);
                })->orWhere(function ($processing) use ($threshold) {
                    $processing->where('status', ExtWebhookEvent::STATUS_PROCESSING)
                        ->where('updated_at', '<=', $threshold);
                })->orWhere(function ($failed) {
                    $failed->where('status', ExtWebhookEvent::STATUS_FAILED)
                        ->where('attempts', '<', self::MAX_FAILED_ATTEMPTS);
                });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'status']);

        foreach ($events as $event) {
            ProcessVoxWebhook::dispatch((int) $event->id);
        }

        $this->table(
            ['scanned', 'redispatched', 'timeout_minutes'],
            [[$events->count(), $events->count(), $minutes]]
        );

        return 0;
    }
}
