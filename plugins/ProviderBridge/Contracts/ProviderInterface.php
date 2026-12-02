<?php

namespace Plugin\ProviderBridge\Contracts;

use Plugin\ProviderBridge\Providers\Vox\DTO\LocationDTO;
use Plugin\ProviderBridge\Providers\Vox\DTO\UserDTO;

/**
 * 上游供应商统一抽象（PROJECT_SPEC 4.4）。
 *
 * 阶段 2 实现范围：地区、用户生命周期、流量查询。
 * 设备（getDevices/resetDevice）、配置获取（getConfig）、余额（getBilling）
 * 将分别在阶段 6 / 阶段 8 扩展。
 */
interface ProviderInterface
{
    /**
     * @param array $filters 可选过滤：country / continent / protocol / q
     * @return LocationDTO[]
     */
    public function getLocations(array $filters = []): array;

    /**
     * 创建用户。上游幂等：external_id 已存在时返回 created=false，可安全重试。
     *
     * @param array $attributes external_id / label / traffic_limit_gb
     * @return array{user: UserDTO, created: bool}
     */
    public function createUser(array $attributes): array;

    public function getUser(string $externalId): UserDTO;

    public function updateUser(string $externalId, array $attributes): UserDTO;

    public function suspendUser(string $externalId): UserDTO;

    public function resumeUser(string $externalId): UserDTO;

    /**
     * 永久删除（不可逆）。业务层默认只 suspend，仅明确业务规则要求时才 delete。
     */
    public function deleteUser(string $externalId): bool;

    /**
     * 按日流量明细（用于共享流量账本，阶段 7）。
     *
     * @param int $days 1-90
     * @return array{external_id: string, days: int, daily: array, month: array}
     */
    public function getTraffic(string $externalId, int $days = 30): array;

    /**
     * 获取节点配置。
     *
     * @param string $protocol wireguard / amneziawg / vless
     * @param int $device 1-5
     * @param string $format json / conf / link
     * @return array|string format=json 返回数组，conf/link 返回纯文本
     */
    public function getConfig(string $externalId, string $location, string $protocol, int $device = 1, string $format = 'json'): array|string;

    /**
     * 设备列表（设备编号 / 最后连接信息，不含密钥）。
     */
    public function getDevices(string $externalId): array;

    /**
     * 重置设备（吊销密钥，下次请求配置时下发新密钥）。
     */
    public function resetDevice(string $externalId, int $device): array;

    /**
     * 上游余额/账单（预付额度、费率、每日成本、剩余天数）。
     *
     * @return array 归一化前的原始响应，字段见 Vox 文档 GET /billing
     */
    public function getBilling(): array;
}
