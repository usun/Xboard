<?php

namespace Plugin\ProviderBridge\Services;

use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

/**
 * 设备槽位限制只在插件校验，不向上游提交未公开支持的 max_devices 修改参数。
 */
class DeviceAccessService
{
    public function planLimit(array $access): int
    {
        return max(1, min(5, (int) $access['mapping']->max_devices));
    }

    public function effectiveLimit(int $planLimit, ?int $providerLimit, ?bool $demo): int
    {
        return min($planLimit, $providerLimit ?? 5, $demo === true ? 2 : 5);
    }

    public function providerLimit(array $devices): int
    {
        $limit = $devices['max_devices'] ?? null;
        if (filter_var($limit, FILTER_VALIDATE_INT) === false || $limit < 1 || $limit > 5) {
            throw new VoxApiException('上游未返回有效的设备上限', 502, 'invalid_response');
        }
        return (int) $limit;
    }

    public function assertAllowed(VoxClient $client, array $access, ?ExtUserBinding $binding, int $device): void
    {
        $planLimit = $this->planLimit($access);
        if ($device < 1 || $device > $planLimit) {
            throw new VoxApiException('所选设备超出套餐上限', 422, 'device_limit_exceeded');
        }

        $demo = $client->cachedDemoMode();
        // 槽位 1、2 不需要额外查询账单；使用 3 至 5 前必须确认非演示模式。
        if ($device > 2 && $demo === null) {
            $billing = $client->getBilling();
            $demo = (bool) ($billing['demo'] ?? false);
        }
        if ($demo === true && $device > 2) {
            throw new VoxApiException('上游演示模式设备超限', 403, 'trial_device_limit');
        }

        if ($binding) {
            $limit = $this->providerLimit($client->getDevices($binding->external_id));
            if ($device > $this->effectiveLimit($planLimit, $limit, $demo)) {
                throw new VoxApiException('所选设备超出上游上限', 422, 'device_limit_exceeded');
            }
        }
    }
}
