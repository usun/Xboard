<?php

namespace Plugin\ProviderBridge\Protocols;

use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

/**
 * ClashMeta 订阅适配器：只为 ProviderBridge 注入的 VLESS Reality 节点补齐
 * Mihomo 的混合密钥交换选项，其余协议处理沿用 Xboard 原实现。
 */
class ClashMeta extends \App\Protocols\ClashMeta
{
    public $flags = ['meta', 'mihomo', 'clash-meta', 'clashmeta', 'verge', 'flclash', 'nekobox', 'clashmetaforandroid'];

    public function __construct($user, $servers, $clientName = null, $clientVersion = null, $userAgent = null)
    {
        [$clientName, $clientVersion] = ClientInfo::restore($this->flags, $clientName, $clientVersion, $userAgent);
        parent::__construct($user, $servers, $clientName, $clientVersion, $userAgent);
    }

    public static function registerWithProtocolManager(): void
    {
        ProtocolRegistrar::register([self::class]);
    }

    public function handle()
    {
        $response = parent::handle();
        if (!$response instanceof Response || !is_string($response->getContent())) {
            return $response;
        }

        $voxNames = [];
        foreach ($this->servers as $server) {
            if (str_starts_with((string) ($server['id'] ?? ''), 'vox-') && isset($server['name'])) {
                $voxNames[] = $server['name'];
            }
        }
        if ($voxNames === []) {
            return $response;
        }

        try {
            $config = Yaml::parse($response->getContent());
            if (!is_array($config) || !is_array($config['proxies'] ?? null)) {
                return $response;
            }

            $config = self::enableHybridKeyExchange($config, $voxNames);
            $response->setContent(Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));
        } catch (\Throwable $e) {
            Log::warning('ProviderBridge ClashMeta 兼容选项注入失败', [
                'error_type' => get_class($e),
            ]);
        }

        return $response;
    }

    public static function enableHybridKeyExchange(array $config, array $voxNames): array
    {
        if (!is_array($config['proxies'] ?? null)) {
            return $config;
        }

        foreach ($config['proxies'] as &$proxy) {
            if (
                is_array($proxy)
                && ($proxy['type'] ?? null) === 'vless'
                && in_array($proxy['name'] ?? null, $voxNames, true)
                && is_array($proxy['reality-opts'] ?? null)
            ) {
                $proxy['reality-opts']['support-x25519mlkem768'] = true;
            }
        }
        unset($proxy);

        return $config;
    }
}
