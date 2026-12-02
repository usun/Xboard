<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtSyncLog;
use Plugin\ProviderBridge\Models\ExtUserBinding;

/**
 * 订单同步编排（由 SyncOrderToVox Job 调用）。
 *
 * 设计原则（PROJECT_SPEC 5.3）：
 * - 执行时重新读取订单与用户当前状态，不信任事件载荷
 * - 重复执行安全（幂等），失败抛出异常交由 Job 重试
 * - ext_sync_logs 记录每次执行（含失败），error/context 不含敏感内容
 */
class OrderSyncService
{
    public function __construct(
        private readonly EntitlementService $entitlement,
        private readonly ProviderService $providerService,
    ) {
    }

    public function syncOrder(int $orderId): void
    {
        $startedAt = now();

        $order = Order::query()->find($orderId);
        if (!$order) {
            $this->log('order_sync', 'order:' . $orderId . ':missing', 'failed', 1, $startedAt, [
                'error_code' => 'order_not_found',
            ]);
            return;
        }

        $user = User::query()->find($order->user_id);
        $taskKey = $this->taskKey($order, $user);
        $context = [
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'order_type' => (int) $order->type,
        ];

        try {
            $action = $this->execute($user);
            $this->log('order_sync', $taskKey, 'success', 1, $startedAt, $context + ['action' => $action]);
        } catch (\Throwable $e) {
            $this->log('order_sync', $taskKey, 'failed', 1, $startedAt, $context, [
                'error_code' => $this->errorCode($e),
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ]);
            Log::error('ProviderBridge order sync failed', ['order_id' => $orderId]);
            throw $e; // 交由 Job 重试
        }
    }

    /**
     * 执行权益同步，返回实际动作。
     */
    private function execute(?User $user): string
    {
        $mapping = $this->entitlement->resolve($user);

        try {
            $provider = $this->providerService->getVoxProvider();
        } catch (\RuntimeException) {
            return 'noop_no_provider';
        }

        $account = new AccountManager($this->providerService->getVoxClient(), $provider);

        if ($mapping && $user) {
            $binding = $account->ensureBinding($user);
            return $account->ensureEntitlement($binding);
        }

        // 无权益：对已有绑定的用户执行暂停（成本控制：Vox 活跃即计费）
        $binding = $user ? $account->findBinding($user) : null;
        if ($binding && $binding->status === ExtUserBinding::STATUS_ACTIVE) {
            return $account->suspendEntitlement($binding);
        }

        return 'noop';
    }

    /**
     * 幂等键：订单 + 用户当前权益状态指纹。
     * 权益变化（续费/变更/过期）会生成新指纹，触发重新同步。
     */
    private function taskKey(Order $order, ?User $user): string
    {
        $fingerprint = substr(md5(implode('|', [
            $user?->id ?? 0,
            $user?->plan_id ?? 0,
            $user?->expired_at ?? 0,
            $user?->banned ?? 0,
        ])), 0, 10);

        return 'order:' . $order->id . ':fp:' . $fingerprint;
    }

    private function errorCode(\Throwable $e): string
    {
        return method_exists($e, 'detail') && $e->detail !== ''
            ? (string) $e->detail
            : class_basename($e);
    }

    private function log(
        string $type,
        string $key,
        string $status,
        int $attempts,
        $startedAt,
        array $context = [],
        array $error = [],
    ): void {
        ExtSyncLog::query()->create(array_merge([
            'task_type' => $type,
            'task_key' => mb_substr($key, 0, 191),
            'status' => $status,
            'attempts' => $attempts,
            'context' => $context,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ], $error));
    }
}
