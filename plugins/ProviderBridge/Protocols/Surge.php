<?php

namespace Plugin\ProviderBridge\Protocols;

use App\Utils\Helper;

/** 发行版 Surge 处理器尚无 VLESS；在插件内复用模板和其他协议构造器。 */
class Surge extends \App\Protocols\Surge
{
    public $flags = ['surge', 'surge-ios', 'surge-mac'];

    public function __construct($user, $servers, $clientName = null, $clientVersion = null, $userAgent = null)
    {
        $this->allowedProtocols[] = 'vless';
        // 即使请求没有语义版本号，也必须过滤不支持的传输和加密组合。
        $this->protocolRequirements['*']['vless'] = [];
        [$clientName, $clientVersion] = ClientInfo::restore($this->flags, $clientName, $clientVersion, $userAgent);
        parent::__construct($user, $servers, $clientName, $clientVersion, $userAgent);
    }

    protected function isCompatible($server): bool
    {
        if (($server['type'] ?? '') !== 'vless') {
            if (empty($this->clientVersion)) {
                return true; // 未提供版本时沿用原生的协议白名单，不对空值执行版本比较。
            }
            return parent::isCompatible($server);
        }
        $settings = $server['protocol_settings'] ?? [];
        $network = $settings['network'] ?? 'tcp';
        $flow = $settings['flow'] ?? '';
        if (!in_array($network, ['tcp', 'raw', 'ws', 'grpc'], true)
            || data_get($settings, 'encryption.enabled', false)
            || !in_array($flow, ['', 'none', 'xtls-rprx-vision', 'xtls-rprx-vision-udp443'], true)
            || (!in_array($flow, ['', 'none'], true) && !in_array((int) ($settings['tls'] ?? 0), [1, 2], true))
            || ($network === 'ws' && !in_array($flow, ['', 'none'], true))) {
            return false;
        }
        return self::supportsVless($this->userAgent ?? '', request()->header('User-Agent', ''), request()->input('flag', ''));
    }

    public static function supportsVless(string ...$agents): bool
    {
        $text = implode(' ', $agents);
        // 构建号与语义版本不是同一口径；只使用明确的 Surge 应用版本。
        if (!preg_match('/surge(?:[\s\/_-]*(?:ios|mac))?[\s\/]v?(\d+\.\d+(?:\.\d+)?)/i', $text, $matches)) {
            return true;
        }
        $ios = preg_match('/iphone|ipad|surge[\s\/_-]*ios/i', $text) === 1;
        return version_compare($matches[1], $ios ? '6.0.0' : '6.12.0', '>=');
    }

    public function handle()
    {
        $hasVless = array_filter($this->servers, static fn ($server) => $server['type'] === 'vless');
        if ($hasVless === []) {
            return $this->preserveManagedUrl(parent::handle());
        }

        $proxies = '';
        $names = [];
        $builders = ['shadowsocks' => 'buildShadowsocks', 'vmess' => 'buildVmess', 'trojan' => 'buildTrojan',
            'hysteria' => 'buildHysteria', 'anytls' => 'buildAnyTLS', 'socks' => 'buildSocks', 'http' => 'buildHttp',
            'vless' => 'buildVless'];
        foreach ($this->servers as $server) {
            $builder = $builders[$server['type']] ?? null;
            if ($builder === null) {
                continue;
            }
            if ($server['type'] === 'shadowsocks' && !in_array(data_get($server, 'protocol_settings.cipher'),
                ['aes-128-gcm', 'aes-192-gcm', 'aes-256-gcm', 'chacha20-ietf-poly1305', '2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm'], true)) {
                continue;
            }
            $server['name'] = str_replace(["\r", "\n", ',', '='], [' ', ' ', '，', '＝'], $server['name']);
            $line = self::$builder($server['password'], $server);
            if ($line !== '') {
                $proxies .= $line;
                $names[] = $server['name'];
            }
        }

        $user = $this->user;
        $appName = admin_setting('app_name', 'XBoard');
        $subsDomain = request()->header('Host');
        $subsURL = Helper::getSubscribeUrl($user['token'], $subsDomain ? 'https://' . $subsDomain : null);
        $upload = round($user['u'] / (1024 ** 3), 2);
        $download = round($user['d'] / (1024 ** 3), 2);
        $total = round($user['transfer_enable'] / (1024 ** 3), 2);
        $remaining = $total - $upload - $download;
        $expireDate = $user['expired_at'] === null ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
        $info = "title={$appName}订阅信息, content=上传流量：{$upload}GB\\n下载流量：{$download}GB\\n剩余流量：{$remaining}GB\\n套餐流量：{$total}GB\\n到期时间：{$expireDate}";
        $config = strtr(subscribe_template('surge'), [
            '$subs_link' => $subsURL, '$subs_domain' => $subsDomain ?? '', '$proxies' => $proxies,
            '$proxy_group' => implode(', ', $names), '$subscribe_info' => $info,
        ]);
        $response = response($config, 200)
            ->header('content-type', 'application/octet-stream')
            ->header('content-disposition', "attachment;filename*=UTF-8''" . rawurlencode($appName) . '.conf')
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}");
        return $this->preserveManagedUrl($response);
    }

    private function preserveManagedUrl($response)
    {
        // 自动更新仍须保留格式、节点类型和筛选参数，避免后续拉取发生格式漂移。
        $params = array_intersect_key(request()->query(), array_flip(['flag', 'types', 'filter']));
        $params['flag'] = in_array($params['flag'] ?? '', $this->flags, true) ? $params['flag'] : 'surge';
        $response->setContent(preg_replace_callback('/^(#!MANAGED-CONFIG\s+)(\S+)/m', static function ($match) use ($params) {
            [$url, $fragment] = array_pad(explode('#', $match[2], 2), 2, null);
            [$base, $query] = array_pad(explode('?', $url, 2), 2, '');
            parse_str($query, $existing);
            $url = $base . '?' . http_build_query(array_replace($existing, $params), '', '&', PHP_QUERY_RFC3986);
            return $match[1] . $url . ($fragment === null ? '' : '#' . $fragment);
        }, $response->getContent()));
        return $response;
    }

    public static function buildVless($uuid, $server): string
    {
        $settings = $server['protocol_settings'];
        $config = ["{$server['name']} = vless", Helper::wrapIPv6($server['host']), (string) $server['port'], "username={$uuid}"];
        $tls = (int) ($settings['tls'] ?? 0);
        if ($tls === 2) {
            $config[] = 'sni=' . data_get($settings, 'reality_settings.server_name');
            $config[] = 'reality-public-key=' . data_get($settings, 'reality_settings.public_key');
            $config[] = 'reality-short-id=' . data_get($settings, 'reality_settings.short_id', '');
        } elseif ($tls === 1) {
            $config[] = 'tls=true';
            if ($sni = data_get($settings, 'tls_settings.server_name')) {
                $config[] = 'sni=' . $sni;
            }
            if (data_get($settings, 'tls_settings.allow_insecure')) {
                $config[] = 'skip-cert-verify=true';
            }
        }
        if (!empty($settings['flow']) && $settings['flow'] !== 'none') {
            $config[] = 'flow=' . $settings['flow'];
        }
        if (($settings['network'] ?? '') === 'ws') {
            $config[] = 'ws=true';
            $config[] = 'ws-path=' . data_get($settings, 'network_settings.path', '/');
            if ($host = data_get($settings, 'network_settings.headers.Host')) {
                $config[] = 'ws-headers=Host:' . $host;
            }
        } elseif (($settings['network'] ?? '') === 'grpc') {
            $config[] = 'grpc=true';
            $config[] = 'grpc-service-name=' . data_get($settings, 'network_settings.serviceName', '');
        }
        return implode(', ', $config) . "\r\n";
    }
}
