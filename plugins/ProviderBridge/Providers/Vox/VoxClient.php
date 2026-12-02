<?php

namespace Plugin\ProviderBridge\Providers\Vox;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Plugin\ProviderBridge\Contracts\ProviderInterface;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Providers\Vox\DTO\LocationDTO;
use Plugin\ProviderBridge\Providers\Vox\DTO\UserDTO;

/**
 * Vox Partner API 客户端（v1）。
 *
 * - 鉴权：Authorization: Bearer vxk_...
 * - 超时：连接 5s / 总超时可配（默认 15s）
 * - 429（限流）与 503（上游不可用）做有限次退避重试
 * - 按 detail 错误码判断，不依赖 message
 * - 异常与日志不携带 API Key
 */
class VoxClient implements ProviderInterface
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl = 'https://api.vox-vpn.com/partner/v1',
        private readonly int $timeout = 15,
    ) {
    }

    /**
     * 连接测试：GET / 返回 API 版本与 partner ID。
     */
    public function ping(): array
    {
        return $this->request('get', '/');
    }

    public function getLocations(array $filters = []): array
    {
        $query = array_filter([
            'country' => $filters['country'] ?? null,
            'continent' => $filters['continent'] ?? null,
            'protocol' => $filters['protocol'] ?? null,
            'q' => $filters['q'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $data = $this->request('get', '/locations', $query);

        $locations = [];
        foreach ((array) ($data['locations'] ?? []) as $item) {
            $locations[] = LocationDTO::fromArray((array) $item);
        }

        return $locations;
    }

    public function createUser(array $attributes): array
    {
        $data = $this->request('post', '/users', $attributes);

        return [
            'user' => UserDTO::fromArray((array) ($data['user'] ?? [])),
            'created' => (bool) ($data['created'] ?? false),
        ];
    }

    public function getUser(string $externalId): UserDTO
    {
        $data = $this->request('get', $this->userPath($externalId));

        return UserDTO::fromArray((array) ($data['user'] ?? $data));
    }

    public function updateUser(string $externalId, array $attributes): UserDTO
    {
        $data = $this->request('patch', $this->userPath($externalId), $attributes);

        return UserDTO::fromArray((array) ($data['user'] ?? $data));
    }

    public function suspendUser(string $externalId): UserDTO
    {
        $data = $this->request('post', $this->userPath($externalId, '/suspend'));

        return UserDTO::fromArray((array) ($data['user'] ?? $data));
    }

    public function resumeUser(string $externalId): UserDTO
    {
        $data = $this->request('post', $this->userPath($externalId, '/resume'));

        return UserDTO::fromArray((array) ($data['user'] ?? $data));
    }

    public function deleteUser(string $externalId): bool
    {
        $data = $this->request('delete', $this->userPath($externalId));

        return (bool) ($data['deleted'] ?? false);
    }

    public function getTraffic(string $externalId, int $days = 30): array
    {
        return $this->request('get', $this->userPath($externalId, '/traffic'), [
            'days' => max(1, min(90, $days)),
        ]);
    }

    public function getConfig(string $externalId, string $location, string $protocol, int $device = 1, string $format = 'json'): array|string
    {
        $asText = in_array($format, ['conf', 'link'], true);

        return $this->request('get', $this->userPath($externalId, '/config'), [
            'location' => $location,
            'protocol' => $protocol,
            'device' => max(1, min(5, $device)),
            'format' => $format,
        ], $asText);
    }

    public function getDevices(string $externalId): array
    {
        return $this->request('get', $this->userPath($externalId, '/devices'));
    }

    public function resetDevice(string $externalId, int $device): array
    {
        return $this->request('delete', $this->userPath($externalId, '/devices/' . max(1, min(5, $device))));
    }

    public function getBilling(): array
    {
        return (array) $this->request('get', '/billing');
    }

    /**
     * 合作伙伴账户用量汇总（账户数、在线数、当月流量）。
     */
    public function getUsage(): array
    {
        return (array) $this->request('get', '/usage');
    }

    /**
     * external_id 含 @ / + / : 时必须在路径中做 URL 编码。
     */
    private function userPath(string $externalId, string $suffix = ''): string
    {
        return '/users/' . rawurlencode($externalId) . $suffix;
    }

    /**
     * 发起请求并归一化错误；对 429 / 503 做有限退避重试。
     */
    private function request(string $method, string $path, array $params = [], bool $asText = false): array|string
    {
        $maxAttempts = 3;
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $response = $this->client()->{$method}($path, $params);
            } catch (ConnectionException $e) {
                if ($attempt >= $maxAttempts) {
                    throw new VoxApiException(
                        'Vox API connection failed after ' . $attempt . ' attempts: ' . $e->getMessage(),
                        0,
                        'connection_error'
                    );
                }
                usleep(2_000_000 * $attempt);
                continue;
            }

            if ($response->successful()) {
                if ($asText) {
                    return $response->body();
                }
                return $response->json() ?? [];
            }

            $status = $response->status();
            $detail = (string) ($response->json('detail') ?? '');

            if (in_array($status, [429, 503], true) && $attempt < $maxAttempts) {
                usleep(2_000_000 * $attempt);
                continue;
            }

            throw new VoxApiException(
                sprintf('Vox API error: HTTP %d %s %s [%s]', $status, strtoupper($method), $path, $detail),
                $status,
                $detail,
            );
        }
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(5);
    }
}
