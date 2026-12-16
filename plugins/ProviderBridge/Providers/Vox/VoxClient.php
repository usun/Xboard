<?php

namespace Plugin\ProviderBridge\Providers\Vox;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Plugin\ProviderBridge\Contracts\ProviderInterface;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Providers\Vox\DTO\LocationDTO;
use Plugin\ProviderBridge\Providers\Vox\DTO\UserDTO;

/**
 * Vox Partner API 客户端（/partner/v1，兼容性基线 1.8.0）。
 *
 * - 鉴权：Authorization: Bearer vxk_...
 * - 超时：连接 5s / 总超时可配（默认 15s）
 * - 429（限流）与 503（上游不可用）做有限次退避重试
 * - 按 detail 错误码判断，不依赖 message
 * - 异常与日志不携带 API Key
 */
class VoxClient implements ProviderInterface
{
    public const COMPATIBILITY_BASELINE = '1.8.0';

    public const SUBSCRIPTION_CONCURRENCY = 4;
    public const SUBSCRIPTION_TIMEOUT = 3;
    public const SUBSCRIPTION_CONNECT_TIMEOUT = 2;
    public const SUBSCRIPTION_MAX_RETRIES = 3;

    private array $lastVersionInfo = [];

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl = 'https://api.vox-vpn.com/partner/v1',
        private readonly int $timeout = 15,
        private readonly int $maxAttempts = 3,
        private readonly int $connectTimeout = 5,
    ) {
    }

    /** 订阅链路独立限时，包含首次订阅时的账号绑定兜底请求。 */
    public function forSubscription(): self
    {
        return new self(
            $this->apiKey,
            $this->baseUrl,
            min($this->timeout, self::SUBSCRIPTION_TIMEOUT),
            1,
            self::SUBSCRIPTION_CONNECT_TIMEOUT,
        );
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
        $this->validateDevice($device);
        $asText = in_array($format, ['conf', 'link'], true);

        return $this->request('get', $this->userPath($externalId, '/config'), [
            'location' => $location,
            'protocol' => $protocol,
            'device' => $device,
            'format' => $format,
        ], $asText);
    }

    public function getDevices(string $externalId): array
    {
        return $this->request('get', $this->userPath($externalId, '/devices'));
    }

    /**
     * 并发领取订阅配置；瞬时请求异常最多重试三次，成功地区不重复请求。
     *
     * @return array<string, array|VoxApiException>
     */
    public function getSubscriptionConfigs(string $externalId, array $locations, string $protocol): array
    {
        if ($locations === []) {
            return [];
        }

        $client = $this->forSubscription();
        $path = $this->userPath($externalId, '/config');
        $configs = [];
        $pending = array_values(array_unique($locations));
        for ($retry = 0; $pending !== [] && $retry <= self::SUBSCRIPTION_MAX_RETRIES; $retry++) {
            $responses = Http::pool(function (Pool $pool) use ($client, $path, $pending, $protocol) {
                foreach ($pending as $location) {
                    $client->configureRequest($pool->as($location))->get($path, [
                        'location' => $location,
                        'protocol' => $protocol,
                        'device' => 1,
                        'format' => 'json',
                    ]);
                }
            }, concurrency: self::SUBSCRIPTION_CONCURRENCY);

            $pending = [];
            foreach ($responses as $location => $response) {
                if ($response instanceof \Throwable) {
                    // 不向日志传播可能含鉴权信息的底层异常。
                    $configs[$location] = new VoxApiException('Vox 订阅配置连接失败', 0, 'connection_error');
                } else {
                    try {
                        $configs[$location] = $client->decodeResponse($response, $path);
                    } catch (VoxApiException $e) {
                        $configs[$location] = $e;
                    }
                }
                $result = $configs[$location];
                if ($result instanceof VoxApiException
                    && ($result->httpStatus === 0 || $result->httpStatus === 429 || $result->httpStatus >= 500)) {
                    $pending[] = $location;
                }
            }
        }

        return $configs;
    }

    public function resetDevice(string $externalId, int $device): array
    {
        $this->validateDevice($device);
        return $this->request('delete', $this->userPath($externalId, '/devices/' . $device));
    }

    public function getBilling(): array
    {
        $billing = $this->request('get', '/billing');
        if ((!array_key_exists('demo', $billing) && !array_key_exists('billing_mode', $billing))
            || (array_key_exists('demo', $billing) && !is_bool($billing['demo']))) {
            throw new VoxApiException('上游账单缺少有效的模式信息', 502, 'invalid_response');
        }
        try {
            // 仅缓存模式标记，不缓存余额、账单正文或任何凭证。
            Cache::put($this->metadataKey('demo'), (bool) ($billing['demo'] ?? false), 60);
        } catch (\Throwable) {
            // 元数据缓存失败不覆盖上游已经成功返回的结果。
        }
        return $billing;
    }

    public function cachedDemoMode(): ?bool
    {
        try {
            $value = Cache::get($this->metadataKey('demo'));
            return is_bool($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function versionInfo(): array
    {
        if ($this->lastVersionInfo !== []) {
            return $this->lastVersionInfo;
        }
        try {
            $value = Cache::get($this->metadataKey('version'), []);
            return is_array($value) ? $value : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function metadataKey(string $kind): string
    {
        return 'pb:api:' . $kind . ':' . hash('sha256', rtrim($this->baseUrl, '/') . '|' . $this->apiKey);
    }

    private function recordVersion(Response $response, string $path): void
    {
        $version = $response->header('X-Vox-API-Version');
        if (!$version && $path === '/' && $response->successful()) {
            $version = $response->json('version') ?? $response->json('api_version');
        }
        if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version)) {
            return;
        }
        $this->lastVersionInfo = ['api_version' => $version, 'api_version_checked_at' => gmdate('c')];
        try {
            Cache::put($this->metadataKey('version'), $this->lastVersionInfo, 86400);
        } catch (\Throwable) {
            // 版本记录失败不影响业务响应。
        }
    }

    private function validateDevice(int $device): void
    {
        if ($device < 1 || $device > 5) {
            throw new VoxApiException('设备编号超出有效范围', 422, 'invalid_device');
        }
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
        $maxAttempts = $this->maxAttempts;
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $response = $this->client()->{$method}($path, $params);
            } catch (ConnectionException $e) {
                if ($attempt >= $maxAttempts) {
                    throw new VoxApiException(
                        'Vox API 连接失败，已尝试 ' . $attempt . ' 次',
                        0,
                        'connection_error'
                    );
                }
                usleep(2_000_000 * $attempt);
                continue;
            }

            $status = $response->status();
            if (in_array($status, [429, 503], true) && $attempt < $maxAttempts) {
                $this->recordVersion($response, $path);
                usleep(2_000_000 * $attempt);
                continue;
            }

            return $this->decodeResponse($response, $path, $asText);
        }
    }

    private function decodeResponse(Response $response, string $path, bool $asText = false): array|string
    {
        $this->recordVersion($response, $path);
        if ($response->successful()) {
            if ($asText) {
                return $response->body();
            }
            $data = $response->json();
            if (!is_array($data)) {
                throw new VoxApiException('Vox API 未返回有效的 JSON 对象或数组', 502, 'invalid_response');
            }
            return $data;
        }

        $status = $response->status();
        $rawDetail = $response->json('detail');
        $detail = is_string($rawDetail) && preg_match('/^[a-z][a-z0-9_]{0,79}$/', $rawDetail)
            ? $rawDetail
            : ($status === 422 ? 'validation_error' : 'upstream_error');
        throw new VoxApiException(
            sprintf('Vox API 请求失败：HTTP %d [%s]', $status, $detail),
            $status,
            $detail,
        );
    }

    private function client(): PendingRequest
    {
        return $this->configureRequest(Http::createPendingRequest());
    }

    private function configureRequest(PendingRequest $request): PendingRequest
    {
        return $request->baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout);
    }
}
