<?php

/**
 * 在发行镜像内运行：php plugins/ProviderBridge/tests/client-subscriptions.php。
 * 全程使用虚拟节点、内存模板与配置；禁止数据库和上游 HTTP 请求。
 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\V1\Client\ClientController;
use App\Support\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Plugin\ProviderBridge\Protocols\ClashMeta;
use Plugin\ProviderBridge\Protocols\General;
use Plugin\ProviderBridge\Protocols\Hiddify;
use Plugin\ProviderBridge\Protocols\ProtocolRegistrar;
use Plugin\ProviderBridge\Protocols\Shadowrocket;
use Plugin\ProviderBridge\Protocols\SingBox;
use Plugin\ProviderBridge\Protocols\SingBoxConfig;
use Plugin\ProviderBridge\Protocols\Stash;
use Plugin\ProviderBridge\Protocols\SubscriptionQuota;
use Plugin\ProviderBridge\Protocols\Surge;
use Symfony\Component\Yaml\Yaml;

config(['database.default' => 'client_test_database_forbidden', 'logging.default' => 'null',
    'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'],
    'v2board.show_info_to_server_enable' => 0, 'v2board.show_protocol_to_server_enable' => false]);
Cache::forgetDriver();
Http::fake([]);
Http::preventStrayRequests();
$app->instance(Setting::class, new class {
    public function get($key) { return null; }
});
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// 使用发行镜像本身的模板，覆盖真实处理器与模板之间的契约。
foreach (['singbox' => 'default.sing-box.json', 'clashmeta' => 'default.clash.yaml',
    'stash' => 'default.clash.yaml', 'surge' => 'default.surge.conf'] as $name => $file) {
    Cache::store('redis')->put('subscribe_template:' . $name, file_get_contents(base_path('resources/rules/' . $file)));
}

$user = ['uuid' => '00000000-0000-4000-8000-000000000001', 'token' => 'fixture_token',
    'u' => 1024, 'd' => 2048, 'transfer_enable' => 1024 ** 3, 'expired_at' => null];
$native = ['id' => 1, 'type' => 'vless', 'name' => '自建节点', 'host' => '192.0.2.1', 'port' => 443,
    'password' => $user['uuid'], 'protocol_settings' => ['network' => 'tcp', 'tls' => 2,
        'flow' => 'xtls-rprx-vision', 'reality_settings' => ['server_name' => 'www.microsoft.com',
            'public_key' => 'uT_i_rnC46ulhqn1hThTIY-ZorxHi9KEQC73A9uJO3Q', 'short_id' => '0123456789abcdef'],
        'utls' => ['enabled' => true, 'fingerprint' => 'chrome'], 'encryption' => ['enabled' => false]]];
$vox = array_replace($native, ['id' => 'vox-fixture', 'name' => '香港 · Vox', 'host' => '2001:db8::1',
    'password' => '00000000-0000-4000-8000-000000000002']);
$trojan = array_replace($native, ['id' => 2, 'type' => 'trojan', 'name' => '自建 Trojan', 'protocol_settings' => [
    'network' => 'tcp', 'tls' => 1, 'tls_settings' => ['server_name' => 'example.test', 'allow_insecure' => false]]]);
$classes = [General::class, ClashMeta::class, SingBox::class, Shadowrocket::class, Hiddify::class, Stash::class, Surge::class];
$request = static function (string $flag, string $ua, array $servers, array $extra = [], ?array $overrideUser = null) use ($app, $user) {
    $query = $flag === '' ? $extra : array_replace($extra, ['flag' => $flag]);
    $req = Request::create('https://panel.example.test/api/v1/client/subscribe', 'GET', $query, [], [], ['HTTP_USER_AGENT' => $ua]);
    $app->instance('request', $req);
    return (new ClientController())->doSubscribe($req, $overrideUser ?? $user, $servers);
};

$passed = 0;
$failed = 0;
$check = static function (bool $condition, string $message = '断言失败'): void {
    if (!$condition) throw new RuntimeException($message);
};
$test = static function (string $name, callable $run) use (&$passed, &$failed) {
    try {
        $run();
        $passed++;
        echo '通过：' . $name . PHP_EOL;
    } catch (Throwable $e) {
        $failed++;
        echo '失败：' . $name . '；' . get_class($e) . '；' . $e->getMessage() . PHP_EOL;
    }
};

// 可通过管道交给独立的 sing-box 内核执行 check；输出仅含虚拟凭证。
if (isset($argv[1]) && str_starts_with($argv[1], '--emit-sing-box=')) {
    ProtocolRegistrar::register($classes);
    $version = substr($argv[1], strlen('--emit-sing-box='));
    echo $request('sing-box', 'sing-box/' . $version, [$native, $vox])->getContent();
    exit(0);
}

$test('无插件处理器时原生格式匹配仍可独立使用', function () use ($check) {
    $manager = new \App\Support\ProtocolManager(app());
    $check($manager->matchProtocolClassName('sing-box') === \App\Protocols\SingBox::class);
    $check($manager->matchProtocolClassName('stash') === \App\Protocols\Stash::class);
});
$test('协议注册刷新标识缓存且重复注册不重复追加', function () use ($check, $classes) {
    app('protocols.flags');
    ProtocolRegistrar::register($classes);
    $before = app('protocols.manager')->getProtocolClasses();
    ProtocolRegistrar::register($classes);
    $check($before === app('protocols.manager')->getProtocolClasses());
    $check(in_array('singbox', app('protocols.flags'), true));
    $check(in_array('mihomo', app('protocols.flags'), true));
    $check(in_array('surge-ios', app('protocols.flags'), true));
});
$test('识别客户端别名和包含内核标识的真实 UA', function () use ($check) {
    $cases = ['Singbox/1.13.0' => SingBox::class, 'sing-box/1.12.0' => SingBox::class,
        'Hiddify/2.5.0 (sing-box 1.11.0)' => Hiddify::class, 'FlClash/0.8.0' => ClashMeta::class,
        'Mihomo/1.19.0' => ClashMeta::class, 'ClashMetaForAndroid/2.11.0' => ClashMeta::class,
        'clash-meta' => ClashMeta::class, 'Surge Mac/6.12.0' => Surge::class,
        'V2rayNG/1.10.0' => General::class, 'Shadowrocket/2.2.0' => Shadowrocket::class,
        'Stash/3.1.0' => Stash::class];
    foreach ($cases as $ua => $class) {
        $check(app('protocols.manager')->matchProtocolClassName(strtolower($ua)) === $class, '客户端匹配错误：' . $ua);
    }
});
$test('sing-box 原生与 Vox 使用各自 UUID，显式 flag 仍读取 UA 内核版本', function () use ($check, $request, $native, $vox, $user) {
    foreach (['1.10.0', '1.11.0', '1.12.0', '1.13.0', '1.14.0'] as $version) {
        $response = $request('sing-box', 'sing-box/' . $version, [$native, $vox]);
        $config = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $nodes = array_values(array_filter($config['outbounds'], static fn ($node) => $node['type'] === 'vless'));
        $check(count($nodes) === 2 && $nodes[0]['uuid'] === $user['uuid'] && $nodes[1]['uuid'] === $vox['password'], '节点 UUID 错误：' . $version);
        $check($nodes[1]['tls']['reality']['public_key'] === $vox['protocol_settings']['reality_settings']['public_key']);
        $check($nodes[1]['tls']['reality']['short_id'] === '0123456789abcdef');
        $check($nodes[1]['tls']['utls']['fingerprint'] === 'chrome');
        $check($response->headers->has('subscription-userinfo'));
        foreach ($config['outbounds'] as $node) {
            if (in_array($node['type'], ['selector', 'urltest'], true)) {
                $check(in_array($vox['name'], $node['outbounds'], true), '策略组遗漏 Vox 节点');
            }
        }
        if (version_compare($version, '1.11.0', '>=')) {
            $check(!isset($config['inbounds'][0]['sniff'], $config['inbounds'][0]['domain_strategy']));
            $check(!in_array('dns', array_column($config['outbounds'], 'type'), true));
        }
        if (version_compare($version, '1.12.0', '>=')) {
            $check(!isset($config['dns']['servers'][0]['address']));
            $check($config['dns']['servers'][0]['type'] === 'https');
            $check($config['route']['default_domain_resolver'] === 'local');
        }
    }
});
$test('未知内核版本不使用应用版本推测，旧版仍保留已有降级逻辑', function () use ($check, $request, $vox) {
    $check(SingBox::detectCoreVersion('SFM/1.16.0') === null);
    $check(SingBox::detectCoreVersion('singbox/1.12.1') === '1.12.1');
    $config = json_decode($request('sing-box', 'SFM/1.16.0', [$vox])->getContent(), true);
    $check(($config['dns']['servers'][0]['type'] ?? '') === 'https', '未知内核应使用 1.12+ 格式，不将应用版本伪装成内核版本');
    $old = json_decode($request('sing-box', 'sing-box/1.9.0', [$vox])->getContent(), true);
    $check(isset($old['inbounds'][0]['inet4_address']) && !isset($old['inbounds'][0]['address']));
});
$test('Hiddify 和 V2rayNG 的通用订阅保留独立 UUID、Reality 与中文编码', function () use ($check, $request, $native, $vox) {
    foreach (['hiddify', 'v2rayng'] as $flag) {
        $response = $request($flag, '下载器/1.0', [$native, $vox]);
        $body = base64_decode($response->getContent(), true);
        $check($body !== false && substr_count($body, 'vless://') === 2);
        $check(str_contains($body, $vox['password'] . '@[2001:db8::1]:443'));
        $check(str_contains($body, 'security=reality') && str_contains($body, 'flow=xtls-rprx-vision'));
        $check(str_contains($body, 'fp=chrome') && str_contains($body, 'sid=0123456789abcdef'));
        $check(str_contains($body, rawurlencode($vox['name'])));
    }
});
$test('Mihomo、FlClash 和 ClashMeta 输出有效 YAML 且保留原生节点', function () use ($check, $request, $native, $vox) {
    foreach (['mihomo', 'flclash', 'meta', 'clash-meta'] as $flag) {
        $config = Yaml::parse($request($flag, '下载器/1.0', [$native, $vox])->getContent());
        $check(count($config['proxies']) === 2);
        $check($config['proxies'][1]['uuid'] === $vox['password']);
        $check($config['proxies'][1]['reality-opts']['support-x25519mlkem768'] === true);
        $check(!isset($config['proxies'][0]['reality-opts']['support-x25519mlkem768']));
        $check(in_array($vox['name'], $config['proxy-groups'][0]['proxies'], true));
    }
});
$test('Shadowrocket 专用链接包含上游 UUID 与 Reality 参数', function () use ($check, $request, $vox) {
    $body = base64_decode($request('shadowrocket', 'Shadowrocket/2.2.0', [$vox])->getContent(), true);
    preg_match('/vless:\/\/([^?]+)\?([^\r\n]+)/', $body, $matches);
    $check(str_contains(base64_decode($matches[1]), $vox['password']));
    parse_str($matches[2], $params);
    $check($params['pbk'] === $vox['protocol_settings']['reality_settings']['public_key']);
    $check($params['sid'] === '0123456789abcdef' && $params['xtls'] === '2');
});
$test('Stash 专用 YAML 包含上游 UUID、Reality 与 Vision', function () use ($check, $request, $vox) {
    $config = Yaml::parse($request('stash', 'Stash/3.3.0', [$vox])->getContent());
    $check($config['proxies'][0]['uuid'] === $vox['password']);
    $check($config['proxies'][0]['flow'] === 'xtls-rprx-vision');
    $check($config['proxies'][0]['reality-opts']['short-id'] === '0123456789abcdef');
    $old = Yaml::parse($request('stash', 'Stash/3.0.0', [$vox])->getContent());
    $check($old['proxies'] === [], '明确旧版本不应包含 Reality 节点');
    $unknown = Yaml::parse($request('stash', '下载器/1.0', [$vox])->getContent());
    $check($unknown['proxies'][0]['uuid'] === $vox['password']);
});
$test('Surge VLESS Reality 与其他协议共存，策略组及更新地址保持完整', function () use ($check, $request, $native, $vox, $trojan) {
    $body = $request('surge-ios', 'Surge/6.0.0 (iPhone)', [$native, $vox, $trojan], ['types' => 'vless,trojan'])->getContent();
    $check(str_contains($body, $vox['name'] . ' = vless, [2001:db8::1], 443, username=' . $vox['password']));
    $check(str_contains($body, 'reality-public-key=' . $vox['protocol_settings']['reality_settings']['public_key']));
    $check(str_contains($body, 'reality-short-id=0123456789abcdef') && str_contains($body, 'flow=xtls-rprx-vision'));
    $check(str_contains($body, '自建 Trojan = trojan'));
    $check(str_contains($body, 'auto = url-test, 自建节点, ' . $vox['name'] . ', 自建 Trojan'));
    $check(str_contains(strtok($body, "\n"), 'flag=surge-ios') && str_contains(strtok($body, "\n"), 'types=vless%2Ctrojan'));
    $check(!str_contains($body, '$proxies') && !str_contains($body, '$proxy_group'));
});
$test('Surge 明确旧版本不输出 VLESS，Mac 与 iOS 分别判断且未知 UA 不伪造版本', function () use ($check, $request, $vox, $trojan) {
    foreach (['Surge/5.0.0 (iPhone)', 'Surge Mac/6.11.0', 'Surge/6.0.0 (Macintosh)'] as $ua) {
        $check(!Surge::supportsVless($ua));
        $body = $request('', $ua, [$vox, $trojan])->getContent();
        $check(!str_contains($body, ' = vless') && str_contains($body, '自建 Trojan = trojan'));
    }
    $check(Surge::supportsVless('Surge Mac/6.12.0'));
    $check(Surge::supportsVless('Surge/6.0.0', 'surge-ios'));
    $check(Surge::supportsVless('Surge/3500'));
});
$test('空 Provider 列表和节点筛选继续走原生流程，不请求上游', function () use ($check, $request, $native, $vox) {
    $config = Yaml::parse($request('meta', '', [$native])->getContent());
    $check(count($config['proxies']) === 1 && $config['proxies'][0]['uuid'] === $native['password']);
    $body = base64_decode($request('v2rayng', '', [$native, $vox], ['filter' => '香港'])->getContent(), true);
    $check(str_contains($body, $vox['password']) && !str_contains($body, $native['password']));
    $check($request('hiddify', '', [])->getContent() === '');
    $check(Http::recorded()->isEmpty(), '兼容验证不应请求上游');
});
$test('DNS 迁移保持 HTTPS 路径、端口、解析器和拦截响应语义', function () use ($check) {
    $config = SingBoxConfig::adapt(['dns' => ['servers' => [
        ['tag' => 'dns', 'address' => 'https://dns.example.test:8443/custom?key=fixture', 'address_resolver' => 'bootstrap'],
        ['tag' => 'bootstrap', 'address' => 'local'], ['tag' => 'blocked', 'address' => 'rcode://name_error'],
    ], 'rules' => [['domain_suffix' => ['blocked.test'], 'server' => 'blocked']], 'final' => 'blocked']], '1.13.0');
    $check($config['dns']['servers'][0]['server_port'] === 8443);
    $check($config['dns']['servers'][0]['path'] === '/custom?key=fixture');
    $check($config['dns']['servers'][0]['domain_resolver']['server'] === 'bootstrap');
    $check($config['dns']['rules'][0]['action'] === 'predefined' && $config['dns']['rules'][0]['rcode'] === 'NXDOMAIN');
    $check($config['dns']['rules'][1] === ['action' => 'predefined', 'rcode' => 'NXDOMAIN']);
    $check(SingBoxConfig::adapt($config, '1.13.0') === $config, '迁移应幂等');
});
$test('指定格式仍保留自建 Hysteria2 的客户端版本过滤，未知版本不触发空值比较', function () use ($check, $request, $native) {
    $hysteria = array_replace($native, ['type' => 'hysteria', 'name' => '自建 Hysteria2',
        'protocol_settings' => ['version' => 2, 'tls' => ['server_name' => 'example.test', 'allow_insecure' => false]]]);
    foreach ([['flclash', 'FlClash/0.8.0', true], ['flclash', 'FlClash/0.7.0', false],
        ['meta', 'Mihomo/1.19.0', true], ['flclash', '下载器/1.0', true]] as [$flag, $ua, $included]) {
        $config = Yaml::parse($request($flag, $ua, [$hysteria])->getContent());
        $check(in_array('hysteria2', array_column($config['proxies'], 'type'), true) === $included, 'Hysteria2 版本过滤错误：' . $ua);
    }
    foreach ([['v2rayng', 'v2rayNG/1.9.5', true], ['v2rayng', 'v2rayNG/1.8.0', false],
        ['shadowrocket', 'Shadowrocket/2600', true], ['shadowrocket', 'Shadowrocket/1900', false]] as [$flag, $ua, $included]) {
        $body = base64_decode($request($flag, $ua, [$hysteria])->getContent(), true);
        $check(str_contains($body, 'hysteria2://') === $included, '通用客户端版本过滤错误：' . $ua);
    }
});

$test('订阅头折算保持总量为套餐额度，剩余等于用户端口径', function () use ($check) {
    $quota = 1024 ** 3;
    $values = SubscriptionQuota::headerValues(['available' => true, 'unlimited' => false,
        'total_used_bytes' => 1024 + 2048 + 4096], 1024, 2048, $quota);
    $check($values === ['upload' => 1024, 'download' => 2048 + 4096, 'total' => $quota]);
    $check($values['total'] - $values['upload'] - $values['download'] === $quota - 7168);
    // 账期未同步与无限额度都回退原生值，不伪造剩余。
    $check(SubscriptionQuota::headerValues(['available' => false, 'unlimited' => false, 'total_used_bytes' => null],
        1024, 2048, $quota) === ['upload' => 1024, 'download' => 2048, 'total' => $quota]);
    $check(SubscriptionQuota::headerValues(['available' => true, 'unlimited' => true, 'total_used_bytes' => 7168],
        1024, 2048, 0) === ['upload' => 1024, 'download' => 2048, 'total' => 0]);
    // 超额时收敛到额度内，客户端显示剩余 0 而不是负数。
    $check(SubscriptionQuota::headerValues(['available' => true, 'unlimited' => false, 'total_used_bytes' => 900],
        100, 200, 800) === ['upload' => 100, 'download' => 700, 'total' => 800]);
});
$test('折算后的共享用量在各客户端订阅中给出一致的总量与剩余', function () use ($check, $request, $native, $vox, $user) {
    $quota = 100 * 1024 ** 3;
    $shared = array_replace($user, ['u' => 1024 ** 3, 'd' => 2048 + 39 * 1024 ** 3, 'transfer_enable' => $quota]);
    $remaining = $quota - $shared['u'] - $shared['d'];
    foreach (['v2rayng', 'meta', 'sing-box', 'stash', 'surge-ios'] as $flag) {
        $info = $request($flag, '下载器/1.0', [$native, $vox], [], $shared)->headers->get('subscription-userinfo');
        $check($info !== null, '缺少订阅头：' . $flag);
        parse_str(str_replace(['; ', ';'], ['&', '&'], $info), $parsed);
        $check((int) $parsed['total'] === $quota, '套餐总量错误：' . $flag);
        $check((int) $parsed['total'] - (int) $parsed['upload'] - (int) $parsed['download'] === $remaining, '剩余流量错误：' . $flag);
    }
    // 没有订阅头、只在正文展示用量的客户端同样使用折算后的数值。
    $body = $request('shadowrocket', 'Shadowrocket/2.2.0', [$native, $vox], [], $shared)->getContent();
    $check(str_contains(base64_decode($body, true), 'TOT:100GB'), 'Shadowrocket 总量错误');
    $body = $request('surge-ios', 'Surge/6.0.0 (iPhone)', [$native, $vox], [], $shared)->getContent();
    $check(str_contains($body, '剩余流量：60GB') && str_contains($body, '套餐流量：100GB'), 'Surge 订阅信息错误');
});

restore_error_handler();
echo "客户端订阅验证完成：通过 {$passed} 项，失败 {$failed} 项。" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
