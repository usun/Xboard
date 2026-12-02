<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProviderLocation;

/**
 * 套餐访问权限解析：用户当前可用的 Vox 地区与协议。
 *
 * 自有节点仍由 Xboard 原生用户组/节点逻辑控制，本服务只负责 Vox 侧授权。
 */
class PlanAccessManager
{
    public function __construct(
        private readonly EntitlementService $entitlement,
    ) {
    }

    /**
     * 解析用户的 Vox 访问授权。
     *
     * @return array{mapping: ExtPlanMapping, provider_id: int, locations: ExtProviderLocation[], protocols: array<string>}|null
     *         无权益时返回 null
     */
    public function resolveAccess(?User $user): ?array
    {
        $mapping = $this->entitlement->resolve($user);
        if (!$mapping) {
            return null;
        }

        // 授权地区 = 套餐映射的地区 ∩ 管理员标记可售的地区
        $locations = ExtProviderLocation::query()
            ->where('provider_id', $mapping->provider_id)
            ->where('sellable', true)
            ->whereIn('location_id', (array) ($mapping->locations ?? []))
            ->orderBy('id')
            ->get();

        return [
            'mapping' => $mapping,
            'provider_id' => (int) $mapping->provider_id,
            'locations' => $locations->all(),
            'protocols' => array_values((array) ($mapping->protocols ?? [])),
        ];
    }

    public function canAccessProtocol(array $access, string $protocol): bool
    {
        return in_array($protocol, $access['protocols'], true);
    }

    public function canAccessLocation(array $access, string $locationId): bool
    {
        foreach ($access['locations'] as $location) {
            if ($location->location_id === $locationId) {
                return true;
            }
        }
        return false;
    }
}
