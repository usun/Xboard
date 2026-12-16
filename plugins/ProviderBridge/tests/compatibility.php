<?php

/**
 * 在发行镜像内运行：php plugins/ProviderBridge/tests/compatibility.php。
 * 使用虚拟凭证、HTTP 替身和内存缓存；应用启动后阻断数据库访问，不发送上游业务请求。
 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Plugin\ProviderBridge\Controllers\Admin\MonitoringController;
use Plugin\ProviderBridge\Controllers\User\DeviceController;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Models\ExtWebhookEvent;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;
use Plugin\ProviderBridge\Protocols\ClashMeta as ProviderBridgeClashMeta;
use Plugin\ProviderBridge\Services\BillingMonitor;
use Plugin\ProviderBridge\Services\DeviceAccessService;
use Plugin\ProviderBridge\Services\PlanAccessManager;
use Plugin\ProviderBridge\Services\ProviderService;
use Plugin\ProviderBridge\Services\VoxSubscriptionAdapter;
use Plugin\ProviderBridge\Services\WebhookHandler;

config(['database.default' => 'compatibility_test_database_forbidden', 'logging.default' => 'null']);
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$passed = 0;
$failed = 0;
$check = static function (bool $condition, string $message = '断言失败'): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$client = static fn () => new VoxClient('vxk_compatibility_fixture', 'https://compatibility.invalid/partner/v1');
$access = static function (int $limit): array {
    $mapping = new ExtPlanMapping();
    $mapping->forceFill(['max_devices' => $limit]);
    return ['mapping' => $mapping];
};
$expectError = static function (callable $call, string $detail) use ($check): VoxApiException {
    try {
        $call();
    } catch (VoxApiException $e) {
        $check($e->detail === $detail, '错误码不符合预期：' . $e->detail);
        return $e;
    }
    throw new RuntimeException('请求本应被拒绝');
};
$test = static function (string $name, callable $run) use (&$passed, &$failed): void {
    Cache::swap(new Repository(new ArrayStore()));
    Http::swap(new Factory());
    Http::preventStrayRequests();
    try {
        $run();
        $passed++;
        echo '通过：' . $name . PHP_EOL;
    } catch (Throwable $e) {
        $failed++;
        echo '失败：' . $name . '；' . get_class($e) . '；' . $e->getMessage() . PHP_EOL;
    }
};

$test('从响应头记录版本，并在同一连接的新客户端读取', function () use ($client, $check) {
    Http::fake(['*' => Http::response(['version' => '1.7.0'], 200, ['X-Vox-API-Version' => '1.8.0'])]);
    $client()->ping();
    $info = $client()->versionInfo();
    $check($info['api_version'] === '1.8.0' && isset($info['api_version_checked_at']));
    $check(!str_contains(json_encode($info), 'vxk_'));
    $other = new VoxClient('vxk_other_fixture', 'https://compatibility.invalid/partner/v1');
    $check($other->versionInfo() === [], '不同凭证的元数据不应混用');
});

$test('无版本响应头时使用根接口版本字段', function () use ($client, $check) {
    Http::fake(['*' => Http::response(['version' => '1.8.0'])]);
    $c = $client();
    $c->ping();
    $check($c->versionInfo()['api_version'] === '1.8.0');
});

$test('1.8 VLESS 域名和新增字段不影响 Reality 节点转换', function () use ($client, $check) {
    $fixture = ['host' => 'de-frankfurt.gw.vox-vpn.com', 'ip' => '203.0.113.20', 'vless' => [
        'address' => 'de-frankfurt.gw.vox-vpn.com', 'port' => 8443,
        'uuid' => '00000000-0000-4000-8000-000000000001', 'sni' => 'www.microsoft.com',
        'public_key' => 'fixture_public_key', 'short_id' => '0123456789abcdef',
    ]];
    Http::fake(['*' => Http::response($fixture)]);
    $data = $client()->getConfig('fixture-user', 'de-frankfurt', 'vless');
    $location = new ExtProviderLocation();
    $location->forceFill(['location_id' => 'de-frankfurt', 'label' => '测试地区']);
    $adapter = app(VoxSubscriptionAdapter::class);
    $server = (new ReflectionMethod($adapter, 'toServerArray'))->invoke($adapter, $data, $location);
    $check($server['host'] === $fixture['host'] && $server['protocol_settings']['tls'] === 2);
    $request = Http::recorded()[0][0];
    $check($request['device'] === 1 && !isset($request['address']));
});

$test('ClashMeta 仅为插件 VLESS Reality 节点补齐 Mihomo 混合密钥交换选项', function () use ($check) {
    $config = ['proxies' => [
        ['name' => 'Vox 节点', 'type' => 'vless', 'reality-opts' => ['public-key' => 'fixture', 'short-id' => 'fixture']],
        ['name' => '自有 Reality 节点', 'type' => 'vless', 'reality-opts' => ['public-key' => 'fixture', 'short-id' => 'fixture']],
        ['name' => 'Vox 非 Reality 节点', 'type' => 'vless'],
    ]];
    $result = ProviderBridgeClashMeta::enableHybridKeyExchange($config, ['Vox 节点']);
    $check($result['proxies'][0]['reality-opts']['support-x25519mlkem768'] === true);
    $check(!isset($result['proxies'][1]['reality-opts']['support-x25519mlkem768']));
    $check(!isset($result['proxies'][2]['reality-opts']));

    ProviderBridgeClashMeta::registerWithProtocolManager();
    $check(app('protocols.manager')->matchProtocolClassName('meta') === ProviderBridgeClashMeta::class);
});

$test('WG 配置保持纯文本，配置正文不进入元数据缓存', function () use ($client, $check) {
    $config = "[Interface]\nPrivateKey = fixture_private_key\n";
    Http::fake(['*' => Http::response($config, 200, ['X-Vox-API-Version' => '1.8.0'])]);
    $c = $client();
    $check($c->getConfig('fixture-user', 'hk', 'wireguard', 2, 'conf') === $config);
    $check(!str_contains(json_encode($c->versionInfo()), 'fixture_private_key'));
});

$test('非法设备编号不会被夹成其他槽位，也不会发出 HTTP 请求', function () use ($client, $expectError, $check) {
    foreach ([0, 6, 999] as $device) {
        $expectError(fn () => $client()->resetDevice('fixture-user', $device), 'invalid_device');
        $expectError(fn () => $client()->getConfig('fixture-user', 'hk', 'wireguard', $device), 'invalid_device');
    }
    $check(Http::recorded()->isEmpty());
});

$test('外部用户 ID 继续进行路径编码', function () use ($client, $check) {
    Http::fake(['*' => Http::response(['max_devices' => 5, 'devices' => []])]);
    $id = 'fixture:a+b@example.test';
    $client()->getDevices($id);
    $check(str_contains(Http::recorded()[0][0]->url(), rawurlencode($id)));
});

$test('套餐只允许两个槽位时，在请求上游前拒绝槽位三', function () use ($client, $access, $expectError, $check) {
    $expectError(fn () => (new DeviceAccessService())->assertAllowed($client(), $access(2), null, 3), 'device_limit_exceeded');
    $check(Http::recorded()->isEmpty());
});

$test('演示模式拒绝槽位三，不创建账户或获取配置', function () use ($client, $access, $expectError, $check) {
    Http::fake(['*' => Http::response(['demo' => true])]);
    $expectError(fn () => (new DeviceAccessService())->assertAllowed($client(), $access(5), null, 3), 'trial_device_limit');
    $requests = Http::recorded();
    $check($requests->count() === 1 && str_ends_with($requests[0][0]->url(), '/billing'));
});

$test('正式模式结合上游设备上限，拒绝超出上游额度的槽位', function () use ($client, $access, $expectError) {
    Http::fake(['*' => Http::response(['max_devices' => 1, 'devices' => []])]);
    $binding = new ExtUserBinding();
    $binding->forceFill(['external_id' => 'fixture-user']);
    $expectError(fn () => (new DeviceAccessService())->assertAllowed($client(), $access(5), $binding, 2), 'device_limit_exceeded');
});

$test('正式模式允许合法的第五个槽位，并复用模式短缓存', function () use ($client, $access, $check) {
    Http::fake(static fn ($request) => Http::response(str_ends_with($request->url(), '/billing')
        ? ['demo' => false] : ['max_devices' => 5, 'devices' => []]));
    $binding = new ExtUserBinding();
    $binding->forceFill(['external_id' => 'fixture-user']);
    $policy = new DeviceAccessService();
    $policy->assertAllowed($client(), $access(5), $binding, 5);
    $policy->assertAllowed($client(), $access(5), $binding, 4);
    $check(Http::recorded()->count() === 3, '模式标记应复用，避免重复查询账单');
});

$test('上游缺少设备上限时不默认授予五个槽位', function () use ($expectError) {
    $expectError(fn () => (new DeviceAccessService())->providerLimit([]), 'invalid_response');
});

$test('无法确认演示状态时不放行高编号槽位', function () use ($client, $access, $expectError, $check) {
    Http::fake(['*' => Http::response(['detail' => 'invalid_api_key'], 401)]);
    $error = $expectError(fn () => (new DeviceAccessService())->assertAllowed($client(), $access(5), null, 5), 'invalid_api_key');
    $check($error->responseStatus() === 502 && Http::recorded()->count() === 1);
});

$test('新版演示设备错误码返回明确提示', function () use ($client, $expectError, $check) {
    Http::fake(['*' => Http::response(['detail' => 'trial_device_limit'], 403)]);
    $e = $expectError(fn () => $client()->getDevices('fixture-user'), 'trial_device_limit');
    $check($e->responseStatus() === 403 && str_contains($e->userMessage(), '2'));
});

$test('422 校验错误数组不触发数组转字符串告警或泄露输入', function () use ($client, $expectError, $check) {
    Http::fake(['*' => Http::response(['detail' => [['input' => 'fixture_sensitive_value']]], 422)]);
    $e = $expectError(fn () => $client()->getDevices('fixture-user'), 'validation_error');
    $check(!str_contains($e->getMessage(), 'fixture_sensitive_value'));
});

$test('非 JSON 成功响应被识别为协议错误', function () use ($client, $expectError) {
    Http::fake(['*' => Http::response('<html>维护中</html>', 200)]);
    $expectError(fn () => $client()->getDevices('fixture-user'), 'invalid_response');
});

$test('空账单不会被误判为正式模式并放行高编号槽位', function () use ($client, $access, $expectError, $check) {
    Http::fake(['*' => Http::response([])]);
    $c = $client();
    $expectError(fn () => (new DeviceAccessService())->assertAllowed($c, $access(5), null, 5), 'invalid_response');
    $check($c->cachedDemoMode() === null);
});

$test('账单保留连续计费和演示数值，剔除未知正文与敏感字段', function () use ($check) {
    $b = BillingMonitor::summarize([
        'billing_interval' => 'continuous', 'charged_through' => '2026-11-29T00:00:00Z',
        'overdraft_cents' => 100, 'overdraft_pct' => 10, 'can_activate' => false, 'demo' => true,
        'trial' => ['devices_per_user' => 2, 'traffic' => ['used_bytes' => 3, 'limit_bytes' => 10],
            'api_key' => 12345, 'config' => 'fixture_private_key'],
        'unknown_body' => 'fixture_private_key',
    ], ['api_version' => '1.8.0']);
    $check($b['api_version'] === '1.8.0' && $b['billing_interval'] === 'continuous');
    $check($b['can_activate'] === false && $b['trial']['traffic']['limit_bytes'] === 10);
    $check(!isset($b['trial']['api_key']) && !str_contains(json_encode($b), 'fixture_private_key'));
    $check(BillingMonitor::summarize([])['trial'] === []);
});

$test('无权益查询设备直接拒绝，不访问数据库或上游', function () use ($app, $check) {
    $app->instance(PlanAccessManager::class, new class extends PlanAccessManager {
        public function __construct() {}
        public function resolveAccess(?App\Models\User $user): ?array { return null; }
    });
    $request = Request::create('/devices');
    $request->setUserResolver(static fn () => new App\Models\User());
    $response = (new DeviceController(new ProviderService()))->index($request);
    $check($response->getStatusCode() === 403 && Http::recorded()->isEmpty());
});

$test('控制器拒绝非法重置编号，避免误重置其他设备', function () use ($check) {
    $response = (new DeviceController(new ProviderService()))->destroy(Request::create('/devices/999', 'DELETE'), 999);
    $check($response->getStatusCode() === 422 && Http::recorded()->isEmpty());
});

$test('重置时可清除当前授权地区的 VLESS 短缓存', function () use ($check) {
    $adapter = app(VoxSubscriptionAdapter::class);
    $location = new ExtProviderLocation();
    $location->forceFill(['location_id' => 'hk']);
    $key = (new ReflectionMethod($adapter, 'cacheKey'))->invoke($adapter, 'fixture-user', 'hk', 'vless');
    Cache::put($key, 'fixture_old_config', 60);
    $adapter->forgetConfigCache('fixture-user', [$location]);
    $check(Cache::get($key) === null);
});

$test('新版演示与转正式事件均派发账单核对，不恢复用户', function () use ($app, $check) {
    $dispatcher = new class($app) extends Illuminate\Bus\Dispatcher {
        public array $captured = [];
        public function dispatch($command) { $this->captured[] = $command; }
    };
    $app->instance(Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);
    $handler = new WebhookHandler(new ProviderService());
    foreach (['partner.trial_limit_reached', 'partner.live'] as $type) {
        $event = new ExtWebhookEvent();
        $event->forceFill(['event_type' => $type]);
        $result = (new ReflectionMethod($handler, 'dispatch'))->invoke($handler, $event);
        $check($result === 'processed');
    }
    $check(count($dispatcher->captured) === 2);
    foreach ($dispatcher->captured as $job) {
        $check($job instanceof Plugin\ProviderBridge\Jobs\CheckVoxBilling);
    }
});

$test('运营监控仍返回版本、计费和演示摘要字段', function () use ($app, $check) {
    $app->instance(BillingMonitor::class, new class extends BillingMonitor {
        public function __construct() {}
        public function check(): array {
            return self::summarize(['demo' => true, 'billing_interval' => 'continuous',
                'can_activate' => false, 'trial' => ['devices_per_user' => 2]], ['api_version' => '1.8.0'])
                + ['level' => 'ok'];
        }
    });
    $response = (new MonitoringController())->billing(Request::create('/admin/billing'), app(BillingMonitor::class));
    $row = $response->getData(true)['data'];
    $check($row['api_version'] === '1.8.0' && $row['can_activate'] === false);
    $check($row['trial']['devices_per_user'] === 2 && $row['billing_interval'] === 'continuous');
});

$subscriptionConfig = static fn (string $id): array => ['vless' => [
    'address' => $id . '.example.test', 'port' => 443,
    'uuid' => '00000000-0000-4000-8000-000000000001',
]];
$subscriptionAdapter = static function (array $ids): VoxSubscriptionAdapter {
    $provider = new class extends ProviderService {
        public function getVoxClient(): VoxClient {
            return new VoxClient('vxk_subscription_fixture', 'https://subscription.invalid/partner/v1');
        }
    };
    $accessManager = new class($ids) extends PlanAccessManager {
        public function __construct(private array $ids) {}
        public function resolveAccess(?App\Models\User $user): ?array {
            return ['protocols' => ['vless'], 'locations' => array_map(static function ($id) {
                $location = new ExtProviderLocation();
                $location->forceFill(['location_id' => $id, 'label' => $id]);
                return $location;
            }, $this->ids)];
        }
    };
    return new class($provider, $accessManager) extends VoxSubscriptionAdapter {
        protected function ensureBinding(App\Models\User $user, VoxClient $client): ExtUserBinding {
            $binding = new ExtUserBinding();
            $binding->forceFill(['external_id' => 'fixture:a+b@example.test']);
            return $binding;
        }
    };
};

$test('订阅请求独立鉴权、路径编码、短超时，异常最多重试三次且明确拒绝不重试', function () use ($client, $check, $subscriptionConfig) {
    $attempts = [];
    Http::fake(function ($request, array $options) use (&$attempts, $check, $subscriptionConfig) {
        $id = $request['location'];
        $attempts[$id] = ($attempts[$id] ?? 0) + 1;
        $check($options['timeout'] === 3 && $options['connect_timeout'] === 2);
        $check($request->hasHeader('Authorization', 'Bearer vxk_compatibility_fixture'));
        $check($request->hasHeader('Accept', 'application/json'));
        $check(str_contains($request->url(), rawurlencode('fixture:a+b@example.test')));
        $check($request['device'] === 1 && $request['format'] === 'json');
        return match ($id) {
            'limited' => Http::response(['detail' => 'rate_limited'], 429),
            'down' => Http::response(['detail' => 'temporarily_unavailable'], 503),
            'timeout' => Http::failedConnection('fixture_sensitive_value'),
            'invalid' => Http::response('无效 JSON'),
            'denied' => Http::response(['detail' => 'invalid_api_key'], 401),
            'forbidden' => Http::response(['detail' => 'account_suspended'], 403),
            'missing' => Http::response(['detail' => 'location_not_found'], 404),
            default => Http::response($subscriptionConfig($id)),
        };
    });
    $configs = $client()->getSubscriptionConfigs('fixture:a+b@example.test', ['ok', 'limited', 'down', 'timeout', 'invalid', 'denied', 'forbidden', 'missing'], 'vless');
    $check(is_array($configs['ok']));
    foreach (['limited', 'down', 'timeout', 'invalid'] as $id) {
        $check($configs[$id] instanceof VoxApiException, '失败地区应独立返回异常：' . $id);
        $check(!str_contains($configs[$id]->getMessage(), 'fixture_sensitive_value'));
    }
    foreach (['limited', 'down', 'timeout', 'invalid'] as $id) {
        $check($attempts[$id] === 4, '首次请求加三次重试：' . $id);
    }
    foreach (['ok', 'denied', 'forbidden', 'missing'] as $id) {
        $check($attempts[$id] === 1, '成功和明确拒绝不得重试：' . $id);
    }
});

$test('重试中恢复后立即停止该地区重试，并保留其他成功结果', function () use ($client, $check, $subscriptionConfig) {
    $attempts = [];
    Http::fake(function ($request) use (&$attempts, $subscriptionConfig) {
        $id = $request['location'];
        $attempts[$id] = ($attempts[$id] ?? 0) + 1;
        $successOn = ['ok' => 1, 'recover' => 3, 'last' => 4][$id];
        return $attempts[$id] < $successOn
            ? Http::response(['detail' => 'temporarily_unavailable'], 503)
            : Http::response($subscriptionConfig($id));
    });
    $configs = $client()->getSubscriptionConfigs('fixture-user', ['ok', 'recover', 'last'], 'vless');
    $check($attempts === ['ok' => 1, 'recover' => 3, 'last' => 4]);
    foreach (['ok', 'recover', 'last'] as $id) {
        $check(is_array($configs[$id]) && $configs[$id]['vless']['address'] === $id . '.example.test');
    }
});

$test('地区失败仅移除当次节点，恢复后重新获取，并复用成功缓存保持排序', function () use ($check, $subscriptionAdapter, $subscriptionConfig) {
    $failed = true;
    Http::fake(function ($request) use (&$failed, $subscriptionConfig) {
        return $failed && $request['location'] === 'bad'
            ? Http::response(['detail' => 'temporarily_unavailable'], 503)
            : Http::response($subscriptionConfig($request['location']));
    });
    $adapter = $subscriptionAdapter(['a', 'bad', 'c']);
    $user = new App\Models\User();
    $check(array_column($adapter->buildServers($user), 'id') === ['vox-a', 'vox-c']);
    $check(Http::recorded()->count() === 6);
    $failed = false;
    $check(array_column($adapter->buildServers($user), 'id') === ['vox-a', 'vox-bad', 'vox-c']);
    $check(Http::recorded()->count() === 7, '第二次应仅重新请求失败地区');
    $check(count($adapter->buildServers($user)) === 3 && Http::recorded()->count() === 7, '全缓存命中不应请求上游');
    Carbon\Carbon::setTestNow(Carbon\Carbon::now()->addSeconds(61));
    try {
        $check(count($adapter->buildServers($user)) === 3 && Http::recorded()->count() === 10, '成功配置只能短缓存 60 秒');
    } finally {
        Carbon\Carbon::setTestNow();
    }
});

$test('全部地区失败时返回空 Vox 列表，下次订阅仍重新尝试', function () use ($check, $subscriptionAdapter) {
    Http::fake(['*' => Http::response(['detail' => 'temporarily_unavailable'], 503)]);
    $adapter = $subscriptionAdapter(['a', 'b']);
    $user = new App\Models\User();
    $check($adapter->buildServers($user) === [] && Http::recorded()->count() === 8);
    $check($adapter->buildServers($user) === [] && Http::recorded()->count() === 16);
});

$test('无效节点配置单独跳过且不写缓存', function () use ($check, $subscriptionAdapter, $subscriptionConfig) {
    Http::fake(fn ($request) => Http::response($request['location'] === 'invalid'
        ? ['vless' => ['address' => 'fixture.example.test', 'uuid' => 'fixture_uuid']]
        : $subscriptionConfig($request['location'])));
    $adapter = $subscriptionAdapter(['invalid', 'ok']);
    $user = new App\Models\User();
    $check(array_column($adapter->buildServers($user), 'id') === ['vox-ok']);
    $check(array_column($adapter->buildServers($user), 'id') === ['vox-ok']);
    $check(Http::recorded()->count() === 3, '无效地区应重新获取，成功地区应命中缓存');
});

$test('请求池意外异常仍保留已缓存的成功节点', function () use ($check, $subscriptionAdapter, $subscriptionConfig) {
    $key = 'pb:cfg:' . md5('fixture:a+b@example.test|cached|vless');
    Cache::put($key, $subscriptionConfig('cached'), 60);
    Http::fake(static function () { throw new RuntimeException('fixture_sensitive_value'); });
    $servers = $subscriptionAdapter(['cached', 'missing'])->buildServers(new App\Models\User());
    $check(array_column($servers, 'id') === ['vox-cached']);
});

$test('订阅覆盖全部十九个授权地区，超过十个也不截断且复用缓存', function () use ($check, $subscriptionAdapter, $subscriptionConfig) {
    Http::fake(fn ($request) => Http::response($subscriptionConfig($request['location'])));
    $ids = array_map(fn ($n) => 'region-' . $n, range(1, 19));
    $adapter = $subscriptionAdapter($ids);
    $user = new App\Models\User();
    $servers = $adapter->buildServers($user);
    $check(count($servers) === 19 && Http::recorded()->count() === 19);
    $check(array_column($servers, 'id') === array_map(fn ($id) => 'vox-' . $id, $ids));
    $check($adapter->buildServers($user) === $servers && Http::recorded()->count() === 19);
});

$test('十个以后的授权地区照常返回，局部失败只移除对应地区', function () use ($check, $subscriptionAdapter, $subscriptionConfig) {
    Http::fake(fn ($request) => $request['location'] === 'region-2'
        ? Http::response(['detail' => 'temporarily_unavailable'], 503)
        : Http::response($subscriptionConfig($request['location'])));
    $ids = array_map(fn ($n) => 'region-' . $n, range(1, 19));
    $servers = $subscriptionAdapter($ids)->buildServers(new App\Models\User());
    $expected = array_values(array_filter($ids, fn ($id) => $id !== 'region-2'));
    $check(array_column($servers, 'id') === array_map(fn ($id) => 'vox-' . $id, $expected));
    $check(Http::recorded()->count() === 22, '十九次首次请求加失败地区三次重试');
});

$test('无授权地区时不请求上游，也不创建绑定', function () use ($check, $subscriptionAdapter) {
    $check($subscriptionAdapter([])->buildServers(new App\Models\User()) === []);
    $check(Http::recorded()->isEmpty());
});

$test('同一请求重复进入订阅 Hook 不重试失败地区、不重复添加节点，新请求可恢复', function () use ($app, $check, $subscriptionAdapter, $subscriptionConfig) {
    $failed = true;
    Http::fake(fn ($request) => $failed && $request['location'] === 'bad'
        ? Http::response(['detail' => 'temporarily_unavailable'], 503)
        : Http::response($subscriptionConfig($request['location'])));
    $app->instance(VoxSubscriptionAdapter::class, $subscriptionAdapter(['ok', 'bad']));
    try {
        $plugin = new Plugin\ProviderBridge\Plugin('provider_bridge');
        $user = new App\Models\User();
        $user->forceFill(['id' => 123]);
        $request = Request::create('/s/fixture');
        $native = [['id' => 1, 'name' => '自有节点']];
        $first = $plugin->mergeVoxServers($native, $user, $request);
        $check(array_column($first, 'id') === [1, 'vox-ok']);
        $check($plugin->mergeVoxServers($first, $user, $request) === $first);
        $check(Http::recorded()->count() === 5, '同一请求重复进入 Hook 不得重置重试次数');
        $failed = false;
        // 替换 HTTP 替身，使下一次请求模拟上游恢复。
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(fn ($request) => Http::response($subscriptionConfig($request['location'])));
        $next = $plugin->mergeVoxServers($native, $user, Request::create('/s/fixture'));
        $check(array_column($next, 'id') === [1, 'vox-ok', 'vox-bad']);
        $check(Http::recorded()->count() === 1, '新请求应只重新获取失败地区');
    } finally {
        $app->forgetInstance(VoxSubscriptionAdapter::class);
    }
});

$test('订阅节点翻译国家城市、保留线路编号，并为未知字段回退原名称', function () use ($check, $subscriptionConfig) {
    $adapter = app(VoxSubscriptionAdapter::class);
    $convert = new ReflectionMethod($adapter, 'toServerArray');
    $fixtures = [
        ['DE', 'Germany', 'Frankfurt', '德国（法兰克福）'],
        ['BR', 'Brazil', 'São Paulo', '巴西（圣保罗）'],
        ['JP', 'Japan', 'Tokyo 2', '日本（东京 2）'],
        ['US', 'United States', 'Oregon 2', '美国（俄勒冈州 2）'],
        ['HK', 'Hong Kong', 'Hong Kong', '香港'],
        ['SG', 'Singapore', 'Singapore', '新加坡'],
        ['JP', 'Japan', '东京', '日本（东京）'],
        ['JP', 'Japan', 'Unknown City', '日本（Unknown City）'],
        ['XX', '未知国家', '未知城市', '未知国家（未知城市）'],
        ['FR', 'France', null, '法国'],
        ['', null, null, '原始标签'],
    ];
    foreach ($fixtures as [$code, $country, $city, $expected]) {
        $location = new ExtProviderLocation();
        $location->forceFill(['location_id' => 'fixture', 'country' => $code,
            'country_name' => $country, 'city' => $city, 'label' => '原始标签']);
        $server = $convert->invoke($adapter, $subscriptionConfig('fixture'), $location);
        $check($server['name'] === $expected, '中文名称应保留地区且不追加资源来源：' . $server['name']);
        $check($location->label === '原始标签', '不应修改原始地区数据');
    }
});

$test('订阅账号兜底使用短超时且不重试，通用客户端仍保留原请求策略', function () use ($client, $check, $expectError) {
    $options = [];
    Http::fake(function ($request, array $requestOptions) use (&$options) {
        $options[] = $requestOptions;
        return Http::response(['detail' => 'temporarily_unavailable'], 503);
    });
    $expectError(fn () => $client()->forSubscription()->createUser(['external_id' => 'fixture-user']), 'temporarily_unavailable');
    $check(count($options) === 1 && $options[0]['timeout'] === 3 && $options[0]['connect_timeout'] === 2);
    $expectError(fn () => $client()->ping(), 'temporarily_unavailable');
    $check(count($options) === 4, '通用请求仍应尝试三次');
    $check($options[1]['timeout'] === 15 && $options[1]['connect_timeout'] === 5);
});

restore_error_handler();
echo '兼容性验证完成：通过 ' . $passed . ' 项，失败 ' . $failed . ' 项。' . PHP_EOL;
exit($failed > 0 ? 1 : 0);
