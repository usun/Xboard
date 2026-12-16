<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Support\Facades\Log;

/** 节点展示专用数据：不建立上游绑定、不获取连接配置、不调用订阅 Hook。 */
class NodeListService
{
    public function __construct(
        private readonly PlanAccessManager $accessManager,
        private readonly UserService $userService,
    ) {
    }

    public function forUser(User $user): array
    {
        // 与原生节点列表保持相同的用户可用性判断。
        if (!$this->userService->isAvailable($user)) {
            return [];
        }

        // 只允许原生 NodeResource 的展示字段进入响应，防止泄露连接凭证。
        $nodes = array_map(static fn (array $server) => [
            'id' => $server['id'],
            'type' => $server['type'],
            'version' => $server['version'] ?? null,
            'name' => $server['name'],
            'rate' => $server['rate'],
            'tags' => $server['tags'] ?? [],
            'is_online' => $server['is_online'] ?? null,
            'cache_key' => $server['cache_key'] ?? null,
            'last_check_at' => $server['last_check_at'] ?? null,
            'source' => 'native',
        ], $this->nativeServers($user));

        try {
            $access = $this->accessManager->resolveAccess($user);
            if (!$access) {
                return $nodes;
            }

            $voxNodes = [];
            $seen = [];
            foreach ($access['locations'] as $location) {
                // 只展示套餐授权、地区也支持的协议；不凭空承诺可交付能力。
                $protocols = array_intersect(
                    ['vless', 'wireguard', 'amneziawg'],
                    $access['protocols'],
                    (array) $location->protocols,
                );
                foreach ($protocols as $protocol) {
                    $id = $protocol === 'vless'
                        ? 'vox-' . $location->location_id
                        : 'vox-' . $protocol . '-' . $location->location_id;
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $voxNodes[] = [
                        'id' => $id,
                        'type' => $protocol,
                        'version' => null,
                        'name' => SubscriptionLocationName::forLocation($location),
                        'rate' => 1,
                        'tags' => [],
                        // 本地没有上游心跳，null 表示未知，不能伪造在线或离线。
                        'is_online' => null,
                        'last_check_at' => null,
                        'source' => 'vox',
                        'location_id' => $location->location_id,
                    ];
                }
            }

            return array_merge($nodes, $voxNodes);
        } catch (\Throwable $e) {
            // 扩展数据异常时保留原生节点，不记录异常正文或上游凭证。
            Log::warning('ProviderBridge 节点展示数据获取失败，已保留原生节点', [
                'user_id' => $user->id,
                'error_type' => get_class($e),
            ]);
            return $nodes;
        }
    }

    protected function nativeServers(User $user): array
    {
        return ServerService::getAvailableServers($user);
    }
}
