<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

/**
 * Vox 订阅适配器：把 Vox VLESS+Reality 配置转换为 Xboard 订阅处理器可消费的
 * server 关联数组（经 client.subscribe.servers filter 注入，不落库、不伪造
 * Server 记录，PROJECT_SPEC 6.2）。
 *
 * 注入数组结构依据 Xboard 源码核验（General/ClashMeta/SingBox 协议处理器）：
 * - type=vless，password 传 uuid
 * - protocol_settings.tls=2 表示 Reality
 * - reality_settings.{server_name,public_key,short_id} 为跨协议统一约定
 *
 * 可靠性：
 * - 任何异常一律 fail-open（返回空数组），不影响自有节点订阅输出
 * - VLESS 凭证不做长期缓存：仅 60 秒短缓存用于规避上游限流
 */
class VoxSubscriptionAdapter
{
    /** VLESS 配置短缓存秒数（规避 config 接口 120 req/min 限流） */
    public const CACHE_TTL = 60;

    /** 单次订阅最多注入的地区数（限流保护） */
    public const MAX_LOCATIONS = 10;

    public function __construct(
        private readonly ProviderService $providerService,
        private readonly PlanAccessManager $accessManager,
    ) {
    }

    /**
     * 构建可注入订阅的 Vox server 数组。
     *
     * @return array<int, array>
     */
    public function buildServers(User $user, string $protocol = 'vless'): array
    {
        try {
            $access = $this->accessManager->resolveAccess($user);
            if (!$access || !in_array($protocol, $access['protocols'], true)) {
                return [];
            }

            $client = $this->providerService->getVoxClient();

            // 绑定兜底：订阅时绑定可能尚未建立（如后台手动开通套餐）
            $account = new AccountManager($client, $this->providerService->getVoxProvider());
            $binding = $account->ensureBinding($user);

            $servers = [];
            $locations = array_slice($access['locations'], 0, self::MAX_LOCATIONS);

            foreach ($locations as $location) {
                $config = Cache::remember(
                    $this->cacheKey($binding->external_id, $location->location_id, $protocol),
                    self::CACHE_TTL,
                    fn () => $client->getConfig($binding->external_id, $location->location_id, $protocol)
                );

                if ($server = $this->toServerArray($config, $location)) {
                    $servers[] = $server;
                }
            }

            return $servers;
        } catch (\Throwable $e) {
            // fail-open：Vox 暂时不可用时仍正常返回自有节点订阅（PROJECT_SPEC 6.2 验收点 9）
            Log::warning('ProviderBridge subscribe merge skipped (fail-open)', [
                'user_id' => $user->id,
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);
            return [];
        }
    }

    /**
     * 将 Vox config 响应转换为 Xboard server 数组。
     */
    private function toServerArray(array|string $config, ExtProviderLocation $location): ?array
    {
        if (!is_array($config)) {
            return null;
        }

        $v = $config['vless'] ?? null;
        if (!is_array($v) || empty($v['address']) || empty($v['uuid'])) {
            return null;
        }

        return [
            'id' => 'vox-' . $location->location_id,
            'type' => 'vless',
            'name' => $location->label . ' · Vox',
            'host' => (string) $v['address'],
            'port' => (int) $v['port'],
            'password' => (string) $v['uuid'],
            'rate' => 1,
            'show' => true,
            'group_ids' => [],
            'protocol_settings' => [
                'network' => 'tcp',
                'flow' => $v['flow'] ?? null,
                'tls' => 2, // Reality
                'reality_settings' => [
                    'server_name' => $v['sni'] ?? null,
                    'public_key' => $v['public_key'] ?? null,
                    'short_id' => $v['short_id'] ?? null,
                    'allow_insecure' => false,
                ],
                'utls' => [
                    'enabled' => true,
                    'fingerprint' => $v['fingerprint'] ?? 'chrome',
                ],
                'encryption' => ['enabled' => false],
            ],
        ];
    }

    private function cacheKey(string $externalId, string $locationId, string $protocol): string
    {
        return 'pb:cfg:' . md5($externalId . '|' . $locationId . '|' . $protocol);
    }
}
