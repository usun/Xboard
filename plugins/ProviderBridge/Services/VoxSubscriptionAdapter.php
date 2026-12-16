<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Models\ExtUserBinding;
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
 * - 地区失败仅跳过当次节点；全局异常时保留自有节点订阅输出
 * - VLESS 凭证不做长期缓存：仅 60 秒短缓存用于规避上游限流
 */
class VoxSubscriptionAdapter
{
    /** VLESS 配置短缓存秒数（规避 config 接口 120 req/min 限流） */
    public const CACHE_TTL = 60;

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

            $locations = $access['locations'];
            if ($locations === []) {
                return [];
            }
            $client = $this->providerService->getVoxClient()->forSubscription();
            $binding = $this->ensureBinding($user, $client);

            $configs = [];
            $missing = [];
            foreach ($locations as $location) {
                $id = $location->location_id;
                $configs[$id] = Cache::get($this->cacheKey($binding->external_id, $id, $protocol));
                if ($configs[$id] === null) {
                    $missing[] = $id;
                }
            }

            try {
                $configs = array_replace($configs, $client->getSubscriptionConfigs($binding->external_id, $missing, $protocol));
            } catch (\Throwable $e) {
                // 请求池异常也保留已命中缓存的节点。
                $this->logFailure($user, $e);
            }

            $servers = [];
            // 按授权地区原顺序输出，不受请求完成先后影响。
            foreach ($locations as $location) {
                $id = $location->location_id;
                try {
                    $config = $configs[$id] ?? null;
                    if ($config instanceof \Throwable) {
                        throw $config;
                    }
                    $server = $config === null ? null : $this->toServerArray($config, $location);
                    if ($server === null) {
                        throw new VoxApiException('Vox 订阅配置无效', 502, 'invalid_response');
                    }
                    $servers[] = $server;
                    if (in_array($id, $missing, true)) {
                        try {
                            Cache::put($this->cacheKey($binding->external_id, $id, $protocol), $config, self::CACHE_TTL);
                        } catch (\Throwable $e) {
                            Log::warning('ProviderBridge 订阅配置缓存写入失败，已保留本次节点', [
                                'user_id' => $user->id,
                                'location' => $id,
                                'error_type' => get_class($e),
                            ]);
                        }
                    }
                } catch (\Throwable $e) {
                    // 失败不写缓存、不禁用地区，下次订阅仍可重新获取。
                    $this->logFailure($user, $e, $id);
                }
            }

            return $servers;
        } catch (\Throwable $e) {
            // fail-open：Vox 暂时不可用时仍正常返回自有节点订阅（PROJECT_SPEC 6.2 验收点 9）
            $this->logFailure($user, $e);
            return [];
        }
    }

    /** 绑定可能尚未建立，兜底创建也使用订阅专用客户端。 */
    protected function ensureBinding(User $user, VoxClient $client): ExtUserBinding
    {
        $account = new AccountManager($client, $this->providerService->getVoxProvider());
        return $account->ensureBinding($user);
    }

    private function logFailure(User $user, \Throwable $e, ?string $location = null): void
    {
        Log::warning('ProviderBridge 订阅配置获取失败，已跳过当次节点', [
            'user_id' => $user->id,
            'location' => $location,
            'error_type' => get_class($e),
            'http_status' => $e instanceof VoxApiException ? $e->httpStatus : null,
        ]);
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
        if (!is_array($v) || empty($v['address']) || empty($v['uuid']) || empty($v['port'])) {
            return null;
        }

        return [
            'id' => 'vox-' . $location->location_id,
            'type' => 'vless',
            'name' => SubscriptionLocationName::forLocation($location),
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

    public function forgetConfigCache(string $externalId, array $locations): void
    {
        foreach ($locations as $location) {
            Cache::forget($this->cacheKey($externalId, $location->location_id, 'vless'));
        }
    }

    private function cacheKey(string $externalId, string $locationId, string $protocol): string
    {
        return 'pb:cfg:' . md5($externalId . '|' . $locationId . '|' . $protocol);
    }
}
