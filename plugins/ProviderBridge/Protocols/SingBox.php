<?php

namespace Plugin\ProviderBridge\Protocols;

class SingBox extends \App\Protocols\SingBox
{
    public $flags = ['sing-box', 'singbox', 'sfm'];

    private ?string $coreVersion;

    public function __construct($user, $servers, $clientName = null, $clientVersion = null, $userAgent = null)
    {
        // 显式 flag 只决定格式，内核版本仍从真实请求 UA 提取；不把 SFM 应用版本当内核版本。
        $this->coreVersion = self::detectCoreVersion($userAgent, request()->header('User-Agent'));
        if ($this->coreVersion === null && in_array($clientName, ['sing-box', 'singbox'], true)) {
            $this->coreVersion = $clientVersion;
        }
        parent::__construct($user, $servers, 'sing-box', $this->coreVersion, $userAgent);
    }

    public static function detectCoreVersion(?string ...$agents): ?string
    {
        foreach ($agents as $agent) {
            if (preg_match('/\bsing-?box[\s\/]v?(\d+\.\d+(?:\.\d+)?)/i', $agent ?? '', $matches)) {
                return $matches[1];
            }
        }
        return null;
    }

    protected function buildVless($password, $server)
    {
        // Vox 凭证属于上游账号，不能用面板用户 UUID 替代。
        if (str_starts_with((string) ($server['id'] ?? ''), 'vox-')) {
            $password = $server['password'];
        }
        return parent::buildVless($password, $server);
    }

    protected function loadConfig()
    {
        $config = parent::loadConfig();
        return SingBoxConfig::adapt($config, $this->coreVersion);
    }
}
