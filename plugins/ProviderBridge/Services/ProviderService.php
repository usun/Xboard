<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Contracts\ProviderInterface;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

/**
 * 供应商配置服务：从 ext_providers 读取凭证并构造 API 客户端。
 *
 * 通用入口 getProvider()/getClient() 不绑定具体供应商；getVox* 保留为
 * 兼容别名，内部委托通用方法。API Key 通过 ExtProvider 的 encrypted cast
 * 加密存储，不落明文。
 */
class ProviderService
{
    public const PLUGIN_CODE = 'provider_bridge';
    public const VOX_CODE = 'vox';
    public const VOX_API_KEY_CONFIG = 'vox_api_key';
    public const VOX_WEBHOOK_SECRET_CONFIG = 'vox_webhook_secret';
    public const VOX_BASE_URL_CONFIG = 'vox_api_base_url';

    /**
     * 默认供应商 code（可在插件配置中覆盖）。
     */
    public function defaultProviderCode(): string
    {
        return (string) ($this->pluginConfig()['default_provider'] ?? self::VOX_CODE);
    }

    public function getProvider(?string $code = null): ExtProvider
    {
        $code ??= $this->defaultProviderCode();
        $provider = $this->getStoredProvider($code);

        if (($provider->status ?? 'active') !== 'active') {
            throw new \RuntimeException($code . ' provider 已停用，业务任务不会继续执行');
        }

        return $provider;
    }

    /**
     * 读取已保存的供应商配置，不校验启用状态。
     *
     * 仅用于停用收尾等必须访问上游撤权能力的场景；业务任务应使用
     * getProvider()，以便在供应商停用时拒绝恢复或新建权限。
     */
    public function getStoredProvider(string $code): ExtProvider
    {
        // 通用配置页以明文把 vox_api_key / vox_api_base_url 写入 v2_plugin.config；
        // 业务读取前先同步到 ext_providers（密钥加密、base_url 明文）并清空密钥明文。
        $this->syncVoxConfigFromPlugin();

        $provider = ExtProvider::query()->where('code', $code)->first();

        if (!$provider || empty($provider->api_key)) {
            throw new \RuntimeException($code === self::VOX_CODE
                ? 'Vox provider 尚未配置。请先运行: php artisan provider-bridge:test-connection --api-key=vxk_xxx'
                : $code . ' provider 尚未配置');
        }

        return $provider;
    }

    public function getVoxProvider(): ExtProvider
    {
        return $this->getProvider(self::VOX_CODE);
    }

    public function getStoredVoxProvider(): ExtProvider
    {
        return $this->getStoredProvider(self::VOX_CODE);
    }

    /**
     * 通过注册表构造供应商客户端。
     *
     * @param array<string, mixed> $options
     */
    public function getClient(ExtProvider $provider, array $options = []): ProviderInterface
    {
        return app(ProviderRegistry::class)->make(
            $provider,
            $options + ['timeout' => $this->httpTimeout()]
        );
    }

    public function getVoxClient(): VoxClient
    {
        return $this->getVoxClientForProvider($this->getVoxProvider());
    }

    public function getVoxClientForProvider(ExtProvider $provider): VoxClient
    {
        $client = $this->getClient($provider);

        if (!$client instanceof VoxClient) {
            throw new \RuntimeException('供应商驱动不是 Vox 客户端');
        }

        return $client;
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
        return (string) ($this->pluginConfig()[self::VOX_BASE_URL_CONFIG] ?? 'https://api.vox-vpn.com/partner/v1');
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

    /**
     * 读取插件配置项（供命令与定时任务使用）。
     */
    public function config(string $key, mixed $default = null): mixed
    {
        return $this->pluginConfig()[$key] ?? $default;
    }

    private function httpTimeout(): int
    {
        return max(5, (int) ($this->pluginConfig()['http_timeout'] ?? 15));
    }

    /**
     * 把通用配置页填写的 Vox 连接信息同步到 ext_providers。
     *
     * 核心配置页会把所有字段明文 json_encode 到 v2_plugin.config；密钥不应
     * 长期以明文留在那里。此方法在读取凭证前被调用：
     * - vox_api_key / vox_webhook_secret 非空时写入对应加密字段，并清空明文；
     * - vox_api_base_url 非空且与当前值不同时更新 base_url（明文）。
     *
     * 三个字段均留空/未变化时不做任何写库，避免无意义的更新。
     */
    public function syncVoxConfigFromPlugin(): bool
    {
        $config = $this->pluginConfig();

        // 插件配置项 => ext_providers 字段；敏感字段同步后必须清空明文。
        $fields = [
            self::VOX_API_KEY_CONFIG => ['api_key', true],
            self::VOX_WEBHOOK_SECRET_CONFIG => ['webhook_secret', true],
            self::VOX_BASE_URL_CONFIG => ['base_url', false],
        ];

        $provider = ExtProvider::query()->where('code', self::VOX_CODE)->first();
        $attributes = [];
        $clear = [];
        foreach ($fields as $configKey => [$column, $sensitive]) {
            $value = trim((string) ($config[$configKey] ?? ''));
            if ($value === '') {
                continue;
            }

            // 防止误填的测试值（如 "123"）覆盖真实凭证：API Key 必须是 vxk_ 开头的合法格式。
            // 校验失败时既不写库也不清空明文，让配置页保留该值以提示用户未被接受。
            if ($column === 'api_key' && !preg_match('/^vxk_[A-Za-z0-9_-]{8,}$/', $value)) {
                Log::warning('ProviderBridge 忽略格式非法的 Vox API Key，未覆盖已存凭证');
                continue;
            }

            if ($provider === null || $provider->{$column} !== $value) {
                $attributes[$column] = $value;
            }
            if ($sensitive) {
                $clear[$configKey] = '';
            }
        }

        // 无变更时仅清掉可能残留的敏感明文，否则直接返回。
        if (!$attributes) {
            return $this->clearSensitiveConfig($clear);
        }

        if ($provider === null) {
            $provider = ExtProvider::query()->create([
                'code' => self::VOX_CODE,
                'name' => 'Vox',
                'base_url' => $this->voxBaseUrl(),
                'status' => 'active',
            ]);
        }
        $provider->forceFill($attributes)->save();

        $this->clearSensitiveConfig($clear);

        Log::info('ProviderBridge 已同步插件配置中的 Vox 连接信息', [
            'provider_id' => $provider->id,
            'fields' => array_keys($attributes),
        ]);

        return true;
    }

    /**
     * 清空配置页中的敏感字段明文，保留其余配置项。
     *
     * 直接回写 Plugin，避免核心 updateConfig 按默认值覆盖整份配置。
     */
    private function clearSensitiveConfig(array $values): bool
    {
        if (!$values) {
            return false;
        }

        $config = $this->pluginConfig();
        foreach ($values as $key => $value) {
            $config[$key] = $value;
        }
        Plugin::query()
            ->where('code', self::PLUGIN_CODE)
            ->update(['config' => json_encode($config, JSON_UNESCAPED_UNICODE)]);

        return true;
    }

    /**
     * 兼容旧调用：仅同步 Vox API Key。
     */
    public function syncVoxApiKeyFromConfig(): bool
    {
        return $this->syncVoxConfigFromPlugin();
    }

    private function pluginConfig(): array
    {
        $raw = Plugin::query()->where('code', self::PLUGIN_CODE)->value('config');

        return $raw ? (json_decode($raw, true) ?: []) : [];
    }
}
