<?php

namespace Plugin\ProviderBridge\Services;

use Plugin\ProviderBridge\Contracts\ProviderInterface;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

/**
 * 上游供应商驱动注册表（PROJECT_SPEC 4.4）。
 *
 * 业务服务只依赖 ProviderInterface；新增供应商时在此注册 code => 工厂，
 * 不再把 Vox 的构造细节写死在 ProviderService 中。
 */
class ProviderRegistry
{
    /** @var array<string, callable(ExtProvider, array<string, mixed>): ProviderInterface> */
    private array $drivers = [];

    public function __construct()
    {
        $this->register('vox', static function (ExtProvider $provider, array $options): ProviderInterface {
            return new VoxClient(
                (string) $provider->api_key,
                (string) ($provider->base_url ?: 'https://api.vox-vpn.com/partner/v1'),
                (int) ($options['timeout'] ?? 15),
            );
        });
    }

    /**
     * @param callable(ExtProvider, array<string, mixed>): ProviderInterface $factory
     */
    public function register(string $code, callable $factory): void
    {
        $this->drivers[$code] = $factory;
    }

    public function supports(string $code): bool
    {
        return isset($this->drivers[$code]);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function make(ExtProvider $provider, array $options = []): ProviderInterface
    {
        $code = (string) $provider->code;

        if (!$this->supports($code)) {
            throw new \RuntimeException('未注册的上游供应商: ' . $code);
        }

        return ($this->drivers[$code])($provider, $options);
    }
}
