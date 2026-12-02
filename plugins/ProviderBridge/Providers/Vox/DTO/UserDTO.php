<?php

namespace Plugin\ProviderBridge\Providers\Vox\DTO;

/**
 * 归一化后的上游用户对象。
 *
 * 注意：不要把 Vox 用户 id、Xboard 用户 id 与 external_id 混为一谈。
 */
final class UserDTO
{
    /**
     * @param array $trafficMonth 当前 UTC 自然月用量：up_bytes / down_bytes / total_bytes / total_gb
     */
    public function __construct(
        public readonly ?int $id,
        public readonly string $externalId,
        public readonly ?string $label,
        public readonly string $status,
        public readonly ?string $suspendReason,
        public readonly bool $online,
        public readonly int $devicesUsed,
        public readonly int $maxDevices,
        public readonly array $trafficMonth,
        public readonly ?int $trafficLimitGb,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: isset($data['id']) ? (int) $data['id'] : null,
            externalId: (string) ($data['external_id'] ?? ''),
            label: isset($data['label']) ? (string) $data['label'] : null,
            status: (string) ($data['status'] ?? 'unknown'),
            suspendReason: isset($data['suspend_reason']) ? (string) $data['suspend_reason'] : null,
            online: (bool) ($data['online'] ?? false),
            devicesUsed: (int) ($data['devices_used'] ?? 0),
            maxDevices: (int) ($data['max_devices'] ?? 5),
            trafficMonth: (array) ($data['traffic_month'] ?? []),
            trafficLimitGb: isset($data['traffic_limit_gb']) ? (int) $data['traffic_limit_gb'] : null,
        );
    }
}
