<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\Plugin;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

/**
 * 供应商配置服务：从 ext_providers 读取凭证并构造 API 客户端。
 *
 * API Key 通过 ExtProvider 模型的 encrypted cast 加密存储，不落明文。
 */
class ProviderService
{
    public const PLUGIN_CODE = 'provider_bridge';
    public const VOX_CODE = 'vox';

    public function getVoxProvider(): ExtProvider
    {
        $provider = ExtProvider::query()->where('code', self::VOX_CODE)->first();

        if (!$provider || empty($provider->api_key)) {
            throw new \RuntimeException(
                'Vox provider 尚未配置。请先运行: php artisan provider-bridge:test-connection --api-key=vxk_xxx'
            );
        }

        return $provider;
    }

    public function getVoxClient(): VoxClient
    {
        $provider = $this->getVoxProvider();

        return new VoxClient(
            $provider->api_key,
            $provider->base_url,
            $this->httpTimeout(),
        );
    }

    /**
     * 连接测试并保存/更新供应商记录（api_key 加密入库）。
     *
     * @return array GET / 响应（api_version、partner_id 等）
     */
    public function testConnection(string $apiKey, ?string $baseUrl = null): array
    {
        $baseUrl ??= $this->voxBaseUrl();

        $client = new VoxClient($apiKey, $baseUrl, $this->httpTimeout());
        $info = $client->ping();

        ExtProvider::query()->updateOrCreate(
            ['code' => self::VOX_CODE],
            [
                'name' => 'Vox',
                'base_url' => $baseUrl,
                'api_key' => $apiKey, // encrypted cast 加密存储
                'status' => 'active',
            ]
        );

        return $info;
    }

    public function voxBaseUrl(): string
    {
        return (string) ($this->pluginConfig()['vox_api_base_url'] ?? 'https://api.vox-vpn.com/partner/v1');
    }

    /**
     * 共享流量的安全余量（0.5–1.0）：下发上游限额时只放出剩余额度的一部分，
     * 抵消两岸统计延迟，降低超额风险（PROJECT_SPEC 7.5）。
     */
    public function trafficSafetyMargin(): float
    {
        $value = (float) ($this->pluginConfig()['traffic_safety_margin'] ?? 0.95);

        return max(0.5, min(1.0, $value));
    }

    private function httpTimeout(): int
    {
        return max(5, (int) ($this->pluginConfig()['http_timeout'] ?? 15));
    }

    private function pluginConfig(): array
    {
        $raw = Plugin::query()->where('code', self::PLUGIN_CODE)->value('config');

        return $raw ? (json_decode($raw, true) ?: []) : [];
    }
}
