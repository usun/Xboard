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
     *   - 流量口径:  $this->filter('client.subscribe.servers', [$this, 'applySubscriptionQuota']);
     */
    public function boot(): void
    {
        // 覆盖核心插件配置服务：provider_bridge 配置页保存后立即把 Vox 连接
        // 信息同步到 ext_providers（核心保存动作不触发任何 Hook）。
        // 其他插件的配置保存仍走父类实现，行为不变。
        app()->bind(
            \App\Services\Plugin\PluginConfigService::class,
            \Plugin\ProviderBridge\Services\ProviderBridgeConfigService::class
        );

        // 保留其他扩展预先注册的驱动，并在同一进程内复用注册表。
        app()->singletonIf(\Plugin\ProviderBridge\Services\ProviderRegistry::class);

        // 用插件处理器补齐主流客户端格式；Hiddify 优先于 UA 中附带的内核标识。
        \Plugin\ProviderBridge\Protocols\ProtocolRegistrar::register([
            \Plugin\ProviderBridge\Protocols\General::class,
            \Plugin\ProviderBridge\Protocols\ClashMeta::class,
            \Plugin\ProviderBridge\Protocols\SingBox::class,
            \Plugin\ProviderBridge\Protocols\Shadowrocket::class,
            \Plugin\ProviderBridge\Protocols\Hiddify::class,
            \Plugin\ProviderBridge\Protocols\Stash::class,
            \Plugin\ProviderBridge\Protocols\Surge::class,
        ]);

        // Hook 中只派发任务，不直接请求 Vox API（PROJECT_SPEC 5.3）。
        // order.open.after：订单开通完成（status=COMPLETED，用户权益已落库）
        $this->listen('order.open.after', [$this, 'onOrderEvent']);
        // order.cancel.after：订单取消后的权益补偿
        $this->listen('order.cancel.after', [$this, 'onOrderEvent']);

        // 订阅流量口径：原生 u/d 不含 Vox 用量，客户端按 total-upload-download
        // 算出的剩余会偏大，这里在协议实例化前按用户端流量接口口径折算。
        $this->filter('client.subscribe.servers', [$this, 'applySubscriptionQuota'], 10);

        // VLESS 合并订阅（PROJECT_SPEC 6.2）：在自有节点之后追加 Vox 节点。
        // 适配器内部 fail-open，Vox 不可用时不影响自有节点订阅输出。
        $this->filter('client.subscribe.servers', [$this, 'mergeVoxServers'], 30);

        // 套餐流量重置后重新核算共享额度（PROJECT_SPEC 7.2 账期重置）
        $this->listen('traffic.reset.after', [$this, 'onTrafficReset']);

        // 共享额度双侧控制（PROJECT_SPEC 7.2）：额度耗尽时同时过滤自建节点授权。
        // 原生 getAvailableUsers 只按 u+d 判断，无法感知 Vox 用量。
        $this->filter('server.users.get', [$this, 'filterNodeUsers'], 30);
    }

    /**
     * client.subscribe.servers filter：修正订阅中的流量总量与剩余流量。
     *
     * 原生及各客户端协议只输出 u/d/transfer_enable，Vox 用量不在其中。此处按
     * 用户端流量接口（TrafficReadService::summary）的共享额度口径，把共享已用量
     * 折算到本次请求的用户属性，使订阅头与信息文本的剩余量一致。失败时保持
     * 原生值，不影响订阅输出。
     */
    public function applySubscriptionQuota($servers, $user = null)
    {
        if ($user instanceof \App\Models\User) {
            try {
                \Plugin\ProviderBridge\Protocols\SubscriptionQuota::apply($user);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning(
                    'ProviderBridge 订阅流量口径适配失败，已回退原生值',
                    ['error_type' => get_class($e)]
                );
            }
        }

        return $servers;
    }

    /**
     * client.subscribe.servers filter：追加 Vox VLESS 节点。
     */
    public function mergeVoxServers($servers, $user = null, $request = null)
    {
        if (!$user instanceof \App\Models\User) {
            return $servers;
        }

        $attributes = $request instanceof \Illuminate\Http\Request ? $request->attributes : null;
        $resultKey = 'provider_bridge.subscription.vless.' . $user->id;
        try {
            // 同一请求重复进入 Hook 时复用结果，失败地区也不在本次订阅内重试。
            if ($attributes?->has($resultKey)) {
                $voxServers = $attributes->get($resultKey);
            } else {
                $voxServers = app(\Plugin\ProviderBridge\Services\VoxSubscriptionAdapter::class)
                    ->buildServers($user);
                $attributes?->set($resultKey, $voxServers);
            }
        } catch (\Throwable) {
            $attributes?->set($resultKey, []);
            return $servers;
        }

        if (empty($voxServers)) {
            return $servers;
        }

        $servers = is_array($servers) ? $servers : [];
        $existingIds = array_column($servers, 'id');
        $voxServers = array_filter($voxServers, static fn ($server) => !in_array($server['id'], $existingIds, true));
        return array_merge($servers, $voxServers);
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
     * server.users.get filter：按共享剩余额度过滤自建节点授权用户。
     *
     * 原生查询只排除 u+d >= transfer_enable 的用户；这里叠加 Vox 用量，
     * 使共享额度耗尽后自建与 Vox 两侧同时收敛。过滤失败时保留原生结果，
     * 避免本地账本异常冻结纯自建业务。
     */
    public function filterNodeUsers($users, $node = null)
    {
        if (!$users instanceof \Illuminate\Support\Collection || $users->isEmpty()) {
            return $users;
        }

        try {
            $ids = $users->pluck('id')->map(static fn ($id) => (int) $id)->all();
            $exhausted = app(\Plugin\ProviderBridge\Services\SharedQuotaService::class)
                ->exhaustedUserIds($ids);

            if ($exhausted === []) {
                return $users;
            }

            $blocked = array_flip($exhausted);

            return $users
                ->reject(static fn ($user) => isset($blocked[(int) $user->id]))
                ->values();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                'ProviderBridge 自建节点授权过滤失败，已保留原生结果',
                ['error_type' => get_class($e)]
            );

            return $users;
        }
    }

    /**
     * 插件停用收尾：移除 Hook，并派发上游撤权任务。
     *
     * PluginManager::disable() 只更新 is_enabled 后调用本方法；这里不删除任何
     * 历史账本，也不在请求内直接访问上游。撤权失败由任务重试并记录日志。
     */
    public function cleanup(): void
    {
        foreach ([
            'order.open.after',
            'order.cancel.after',
            'client.subscribe.servers',
            'traffic.reset.after',
            'server.users.get',
        ] as $hook) {
            $this->removeListener($hook);
        }

        try {
            if ($this->getConfig('suspend_on_disable', true)) {
                \Plugin\ProviderBridge\Jobs\SuspendAllBindings::dispatch();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                'ProviderBridge 停用收尾任务派发失败',
                ['error_type' => get_class($e)]
            );
        }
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

        // Webhook 积压补偿：补派超时 pending/processing 与失败事件
        if ($this->getConfig('webhook_backlog_schedule', true)) {
            $schedule->command('provider-bridge:scan-webhook-backlog')
                ->everyTenMinutes()
                ->onOneServer()
                ->withoutOverlapping();
        }

        // 订单开通补偿：已完成但无成功同步记录的订单重新派发
        if ($this->getConfig('pending_order_scan_schedule', true)) {
            $schedule->command('provider-bridge:scan-pending-orders')
                ->everyThirtyMinutes()
                ->onOneServer()
                ->withoutOverlapping();
        }
    }
}
