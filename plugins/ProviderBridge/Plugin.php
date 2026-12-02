<?php

namespace Plugin\ProviderBridge;

use App\Services\Plugin\AbstractPlugin;

class Plugin extends AbstractPlugin
{
    /**
     * 插件启动时调用。
     *
     * 阶段 1 仅保证插件可被正常加载，不注册业务 Hook。
     * 后续阶段在此注册（Hook 已在 master 源码核验，见 PROJECT_SPEC 12.0）：
     *   - 订单同步:  $this->listen('order.open.after', [$this, 'onOrderOpened']);
     *   - VLESS 合并: $this->filter('client.subscribe.servers', [$this, 'mergeVoxServers']);
     */
    public function boot(): void
    {
        // Hook 中只派发任务，不直接请求 Vox API（PROJECT_SPEC 5.3）。
        // order.open.after：订单开通完成（status=COMPLETED，用户权益已落库）
        $this->listen('order.open.after', [$this, 'onOrderEvent']);
        // order.cancel.after：订单取消后的权益补偿
        $this->listen('order.cancel.after', [$this, 'onOrderEvent']);

        // VLESS 合并订阅（PROJECT_SPEC 6.2）：在自有节点之后追加 Vox 节点。
        // 适配器内部 fail-open，Vox 不可用时不影响自有节点订阅输出。
        $this->filter('client.subscribe.servers', [$this, 'mergeVoxServers'], 30);

        // 套餐流量重置后重新核算共享额度（PROJECT_SPEC 7.2 账期重置）
        $this->listen('traffic.reset.after', [$this, 'onTrafficReset']);
    }

    /**
     * client.subscribe.servers filter：追加 Vox VLESS 节点。
     */
    public function mergeVoxServers($servers, $user = null, $request = null)
    {
        if (!$user instanceof \App\Models\User) {
            return $servers;
        }

        try {
            $voxServers = app(\Plugin\ProviderBridge\Services\VoxSubscriptionAdapter::class)
                ->buildServers($user);
        } catch (\Throwable) {
            return $servers;
        }

        if (empty($voxServers)) {
            return $servers;
        }

        return array_merge(is_array($servers) ? $servers : [], $voxServers);
    }

    /**
     * 订单事件统一入口：派发同步任务，由 Job 重读当前状态决定动作。
     */
    public function onOrderEvent(\App\Models\Order $order): void
    {
        dispatch(new \Plugin\ProviderBridge\Jobs\SyncOrderToVox((int) $order->id));
    }

    /**
     * Xboard 流量重置后重新采样：账期起点变化会重新计算剩余额度。
     */
    public function onTrafficReset(\App\Models\User $user): void
    {
        dispatch(new \Plugin\ProviderBridge\Jobs\SyncTraffic((int) $user->id));
    }

    /**
     * 注册计划任务（Console Kernel 调用）。
     */
    public function schedule(\Illuminate\Console\Scheduling\Schedule $schedule): void
    {
        if ($this->getConfig('sync_locations_schedule', false)) {
            $schedule->command('provider-bridge:sync-locations')->hourly()->onOneServer();
        }

        // 权益对账：每小时修正无权益的 active 绑定（Vox 活跃即计费，成本控制关键）
        if ($this->getConfig('reconcile_schedule', true)) {
            $schedule->command('provider-bridge:reconcile-entitlements')
                ->hourly()
                ->onOneServer()
                ->withoutOverlapping();
        }

        // 统一流量账本：默认每 5 分钟采样（Vox 流量计量本身约 1 分钟更新一次）
        if ($this->getConfig('traffic_sync_schedule', true)) {
            $minutes = max(1, min(60, (int) $this->getConfig('traffic_sync_interval_minutes', 5)));

            $schedule->command('provider-bridge:sync-traffic')
                ->cron("*/{$minutes} * * * *")
                ->onOneServer()
                ->withoutOverlapping();
        }

        // 上游余额监控：每小时轮询 /billing，余额不足前告警
        if ($this->getConfig('billing_schedule', true)) {
            $schedule->command('provider-bridge:check-billing')
                ->hourly()
                ->onOneServer()
                ->withoutOverlapping();
        }
    }
}
