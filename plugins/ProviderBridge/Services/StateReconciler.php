<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Plugin\ProviderBridge\Models\ExtTrafficSnapshot;
use Plugin\ProviderBridge\Models\ExtUserBinding;

/**
 * 单用户状态收敛：以 Xboard 当前权益（可选叠加剩余额度）为准修正上游绑定。
 *
 * 与 ReconcileEntitlementsCommand 的区别：这里只处理单个用户，供 Webhook、
 * 流量重置等事件触发；批量对账仍走命令。
 */
class StateReconciler
{
    /** 账本快照的有效期（秒），超过则回退到 Xboard 原生用量判断 */
    public const SNAPSHOT_FRESH_SECONDS = 1800;

    public function __construct(
        private readonly ProviderService $providerService,
        private readonly EntitlementService $entitlement,
    ) {
    }

    /**
     * @param bool $requireTraffic 为 true 时，剩余额度不足则不恢复上游用户
     * @return string 实际动作：unchanged/resumed/suspended/skipped_no_traffic/...
     */
    public function reconcileUser(int $xboardUserId, bool $requireTraffic = false): string
    {
        $user = User::query()->find($xboardUserId);
        if (!$user) {
            return 'user_missing';
        }

        try {
            $provider = $this->providerService->getVoxProvider();
            $client = $this->providerService->getVoxClient();
        } catch (\RuntimeException) {
            return 'no_provider';
        }

        $binding = ExtUserBinding::query()
            ->where('provider_id', $provider->id)
            ->where('xboard_user_id', $xboardUserId)
            ->first();

        if (!$binding) {
            return 'no_binding';
        }

        if ($binding->status === ExtUserBinding::STATUS_DELETED) {
            return 'deleted';
        }

        $account = new AccountManager($client, $provider);

        if (!$this->entitlement->resolve($user)) {
            return $binding->status === ExtUserBinding::STATUS_ACTIVE
                ? $account->suspendEntitlement($binding)
                : 'unchanged';
        }

        if ($requireTraffic && !$this->hasRemaining($user, (int) $provider->id)) {
            return $binding->status === ExtUserBinding::STATUS_ACTIVE
                ? $account->suspendEntitlement($binding)
                : 'skipped_no_traffic';
        }

        if ($binding->status === ExtUserBinding::STATUS_ACTIVE) {
            $binding->forceFill(['last_synced_at' => now()])->save();
            return 'unchanged';
        }

        return $account->ensureEntitlement($binding);
    }

    /**
     * 是否仍有剩余额度：优先使用 30 分钟内的账本快照（含 Vox 用量），
     * 否则回退到 Xboard 原生 u/d（只含自有节点）。
     */
    public function hasRemaining(User $user, ?int $providerId = null): bool
    {
        $quota = (int) ($user->transfer_enable ?? 0);

        if ($quota <= 0) {
            return true;
        }

        $snapshot = ExtTrafficSnapshot::query()
            ->where('xboard_user_id', $user->id)
            ->when($providerId !== null, fn ($query) => $query->where('provider_id', $providerId))
            ->where('sampled_at', '>=', now()->subSeconds(self::SNAPSHOT_FRESH_SECONDS))
            ->latest('sampled_at')
            ->first();

        if ($snapshot) {
            return (int) $snapshot->remaining_bytes > 0;
        }

        return ($quota - (int) ($user->u ?? 0) - (int) ($user->d ?? 0)) > 0;
    }
}
