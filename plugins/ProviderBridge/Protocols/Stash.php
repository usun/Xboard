<?php

namespace Plugin\ProviderBridge\Protocols;

/** 指定格式时仍从真实 UA 恢复版本，避免核心把空版本交给 version_compare。 */
class Stash extends \App\Protocols\Stash
{
    public function __construct($user, $servers, $clientName = null, $clientVersion = null, $userAgent = null)
    {
        foreach ([$userAgent, request()->header('User-Agent')] as $agent) {
            if (preg_match('/\bstash[\s\/]v?(\d+\.\d+(?:\.\d+)?)/i', $agent ?? '', $matches)) {
                $clientVersion = $matches[1];
                break;
            }
        }
        parent::__construct($user, $servers, 'stash', $clientVersion, $userAgent);
    }

    protected function isCompatible($server): bool
    {
        if (!empty($this->clientVersion)) {
            return parent::isCompatible($server);
        }
        // 没有版本时不猜测版本号，仍执行 Stash 永不支持的组合限制。
        return !(($server['type'] === 'trojan' && (int) data_get($server, 'protocol_settings.tls') === 2)
            || ($server['type'] === 'vmess' && data_get($server, 'protocol_settings.network') === 'httpupgrade'));
    }
}
