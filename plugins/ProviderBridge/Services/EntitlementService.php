<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProvider;

/**
 * 用户 Vox 权益判断。
 *
 * 每次判断都重新读取 Xboard 用户当前状态（plan_id / expired_at / banned / 额度），
 * 不信任任何历史事件载荷（PROJECT_SPEC 5.3）。
 */
class EntitlementService
{
    public function __construct(
        private readonly ProviderService $providerService,
    ) {
    }

    /**
     * 解析用户当前可交付的 Vox 权益；无权益或共享额度不足时返回 null。
     *
     * 判定条件（全部满足）：
     * 1. 用户存在且未封禁
     * 2. 套餐未过期（expired_at 为 null 表示永不过期）
     * 3. 存在启用中的套餐映射（plan_id + provider 匹配 + enabled）
     * 4. transfer_enable > 0 且当前账期仍有共享剩余额度（含 Vox 用量）
     *
     * 注意：流量同步、暂停等收尾逻辑需要识别“已耗尽”的映射，应使用
     * resolveBase()，避免因额度为 0 而跳过上游暂停。
     */
    public function resolve(?User $user): ?ExtPlanMapping
    {
        $mapping = $this->resolveBase($user);

        if (!$mapping || !$user) {
            return null;
        }

        $quota = $this->quotaService();
        if (!$quota->hasRemaining($user, (int) $mapping->provider_id)) {
            return null;
        }

        return $mapping;
    }

    /**
     * 只判断基础权益（用户状态、套餐映射），不检查共享剩余额度。
     *
     * 用于流量同步、耗尽暂停、对账等必须处理“额度已用尽”场景的调用方。
     */
    public function resolveBase(?User $user): ?ExtPlanMapping
    {
        if (!$user || $user->banned || $user->plan_id === null) {
            return null;
        }

        if ($user->expired_at !== null && (int) $user->expired_at <= time()) {
            return null;
        }

        try {
            $provider = $this->providerService->getVoxProvider();
        } catch (\RuntimeException) {
            // 供应商尚未配置（未跑 test-connection）时视为无权益
            return null;
        }

        return ExtPlanMapping::query()
            ->where('plan_id', $user->plan_id)
            ->where('provider_id', $provider->id)
            ->where('enabled', true)
            ->first();
    }

    private function quotaService(): SharedQuotaService
    {
        return app(SharedQuotaService::class);
    }
}
