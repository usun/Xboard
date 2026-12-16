<?php

namespace Plugin\ProviderBridge\Commands;

use App\Models\Order;
use Illuminate\Console\Command;
use Plugin\ProviderBridge\Jobs\SyncOrderToVox;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtSyncLog;
use Plugin\ProviderBridge\Services\PluginState;
use Plugin\ProviderBridge\Services\ProviderService;

/**
 * 补扫已完成订单的权益开通。
 *
 * 支付回调、队列或插件停用期间可能丢失 order.open.after 事件，导致订单已完成
 * 但上游权益未同步。这里只针对已映射到 Vox 的套餐，且仅当该订单没有成功同步
 * 记录时重新派发；任务本身会重读订单与用户状态，重复执行安全。
 */
class ScanPendingOrdersCommand extends Command
{
    protected $signature = 'provider-bridge:scan-pending-orders
        {--hours= : 回溯小时数，默认读取插件配置}
        {--limit=200 : 单次最多补派订单数量}';

    protected $description = '补扫已完成但未成功同步 Vox 权益的订单';

    public function handle(ProviderService $providerService): int
    {
        if (!PluginState::canRunBusinessJob()) {
            $this->warn('插件或 Vox 供应商未启用，跳过订单补扫');

            return 0;
        }

        try {
            $provider = $providerService->getVoxProvider();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $planIds = ExtPlanMapping::query()
            ->where('provider_id', $provider->id)
            ->where('enabled', true)
            ->pluck('plan_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        if ($planIds === []) {
            $this->line('没有启用 Vox 权益的套餐映射，跳过订单补扫');

            return 0;
        }

        $hours = $this->option('hours');
        $hours = $hours !== null
            ? (int) $hours
            : (int) $providerService->config('pending_order_scan_hours', 24);
        $hours = max(1, min(720, $hours));

        $limit = max(1, min(1000, (int) $this->option('limit')));
        $threshold = now()->subHours($hours)->timestamp;

        $orders = Order::query()
            ->where('status', Order::STATUS_COMPLETED)
            ->where('updated_at', '>=', $threshold)
            ->whereIn('plan_id', $planIds)
            ->orderBy('id')
            ->limit($limit)
            ->get(['id']);

        $dispatched = 0;

        foreach ($orders as $order) {
            $orderId = (int) $order->id;

            $synced = ExtSyncLog::query()
                ->where('task_type', 'order_sync')
                ->where('task_key', 'like', 'order:' . $orderId . ':%')
                ->where('status', ExtSyncLog::STATUS_SUCCESS)
                ->exists();

            if ($synced) {
                continue;
            }

            SyncOrderToVox::dispatch($orderId);
            $dispatched++;
        }

        $this->table(
            ['scanned', 'redispatched', 'hours'],
            [[$orders->count(), $dispatched, $hours]]
        );

        return 0;
    }
}
