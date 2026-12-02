<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProvider;

/**
 * 用户 Vox 权益判断。
 *
 * 每次判断都重新读取 Xboard 用户当前状态（plan_id / expired_at / banned），
 * 不信任任何历史事件载荷（PROJECT_SPEC 5.3）。
 */
class EntitlementService
{
    public function __construct(
        private readonly ProviderService $providerService,
    ) {
    }

    /**
     * 解析用户当前的 Vox 权益；无权益时返回 null。
     *
     * 判定条件（全部满足）：
     * 1. 用户存在且未封禁
     * 2. 套餐未过期（expired_at 为 null 表示永不过期）
     * 3. 存在启用中的套餐映射（plan_id + provider 匹配 + enabled）
     */
    public function resolve(?User $user): ?ExtPlanMapping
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
}
