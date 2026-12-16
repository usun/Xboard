<?php

/** 在发布镜像内运行；仅使用 SQLite 内存库、内存缓存和虚构数据。 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Resources\NodeResource;
use App\Models\User;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Plugin\ProviderBridge\Controllers\User\NodeController;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Services\EntitlementService;
use Plugin\ProviderBridge\Services\NodeListService;
use Plugin\ProviderBridge\Services\PlanAccessManager;
use Plugin\ProviderBridge\Services\ProviderService;

config([
    'database.default' => 'node_list_test',
    'database.connections.node_list_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'],
    'session.driver' => 'array', 'logging.default' => 'null',
]);
Cache::forgetDriver();
Http::fake([]);
Http::preventStrayRequests();
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// 原生表仅创建本次读链路所需字段；插件表复用真实迁移。
Schema::create('v2_user', function (Blueprint $table) {
    $table->id();
    foreach (['plan_id', 'group_id', 'transfer_enable', 'expired_at', 'banned', 'u', 'd', 'created_at', 'updated_at'] as $column) {
        $table->integer($column)->nullable();
    }
    $table->string('uuid');
});
Schema::create('v2_server', function (Blueprint $table) {
    $table->id();
    foreach (['name', 'type', 'host', 'port', 'group_ids', 'tags', 'protocol_settings', 'rate_time_ranges'] as $column) {
        $table->text($column)->nullable();
    }
    foreach (['show', 'transfer_enable', 'u', 'd', 'sort', 'rate_time_enable', 'parent_id', 'created_at', 'updated_at'] as $column) {
        $table->integer($column)->nullable();
    }
    $table->float('rate')->default(1);
});
foreach ([
    '2026_12_01_000001_create_ext_providers_table.php' => 'CreateExtProvidersTable',
    '2026_12_01_000003_create_ext_plan_mappings_table.php' => 'CreateExtPlanMappingsTable',
    '2026_12_01_000004_create_ext_provider_locations_table.php' => 'CreateExtProviderLocationsTable',
    '2026_12_01_000006_create_ext_traffic_snapshots_table.php' => 'CreateExtTrafficSnapshotsTable',
    '2026_12_06_000010_create_ext_traffic_sync_states_table.php' => 'CreateExtTrafficSyncStatesTable',
] as $file => $class) {
    require dirname(__DIR__) . '/database/migrations/' . $file;
    (new $class())->up();
}

DB::table('v2_user')->insert([
    'id' => 1, 'plan_id' => 7, 'group_id' => 2, 'transfer_enable' => 1024 ** 3,
    'expired_at' => null, 'banned' => 0, 'u' => 0, 'd' => 0,
    'uuid' => '00000000-0000-4000-8000-000000000001',
]);
DB::table('v2_server')->insert([
    'id' => 1, 'name' => '自建测试节点', 'type' => 'vless', 'host' => '192.0.2.1', 'port' => '443',
    'group_ids' => '["2"]', 'show' => 1, 'transfer_enable' => 0, 'u' => 0, 'd' => 0,
    'sort' => 1, 'rate' => 1.5, 'tags' => '["测试"]', 'rate_time_enable' => 0,
    'protocol_settings' => '{"private_key":"fixture_private_key"}',
    'created_at' => time(), 'updated_at' => time(),
]);
ExtProvider::query()->create(['id' => 1, 'name' => '测试供应商', 'code' => 'vox', 'base_url' => 'https://example.invalid']);
ExtPlanMapping::query()->create([
    'provider_id' => 1, 'plan_id' => 7, 'locations' => ['hk', 'jp', 'hidden'],
    'protocols' => ['vless', 'wireguard'], 'max_devices' => 2, 'enabled' => true,
]);
foreach ([['hk', true, ['vless', 'wireguard']], ['jp', true, ['vless']],
    ['hidden', false, ['vless']], ['unauthorized', true, ['vless']]] as [$id, $sellable, $protocols]) {
    ExtProviderLocation::query()->create([
        'provider_id' => 1, 'location_id' => $id, 'label' => $id,
        'country' => $id === 'jp' ? 'JP' : 'HK', 'protocols' => $protocols, 'sellable' => $sellable,
    ]);
}
$provider = new class extends ProviderService {
    public function getVoxProvider(): ExtProvider
    {
        return (new ExtProvider())->forceFill(['id' => 1]);
    }
    public function getVoxClient(): \Plugin\ProviderBridge\Providers\Vox\VoxClient
    {
        throw new RuntimeException('节点展示禁止创建上游客户端');
    }
};
$access = new PlanAccessManager(new EntitlementService($provider));
$service = new NodeListService($access, new UserService());
$user = static fn () => User::findOrFail(1);
$check = static function (bool $ok, string $message = '断言失败'): void {
    if (!$ok) throw new RuntimeException($message);
};
$passed = 0;
$failed = 0;
$test = static function (string $name, callable $run) use (&$passed, &$failed): void {
    DB::beginTransaction();
    try {
        $run();
        $passed++;
        echo '通过：' . $name . PHP_EOL;
    } catch (Throwable $e) {
        $failed++;
        echo '失败：' . $name . '：' . get_class($e) . '：' . $e->getMessage() . PHP_EOL;
    } finally {
        DB::rollBack();
    }
};

$test('合并原生节点与授权地区协议，过滤不可售、未授权和不支持的组合', function () use ($service, $user, $check) {
    $nodes = $service->forUser($user());
    $check(array_column($nodes, 'id') === [1, 'vox-hk', 'vox-wireguard-hk', 'vox-jp']);
    $check(array_column($nodes, 'source') === ['native', 'vox', 'vox', 'vox']);
    foreach (array_slice($nodes, 1) as $node) {
        $check($node['is_online'] === null && $node['last_check_at'] === null);
        $check(!preg_match('/vox|自建|原生/i', $node['name']), '用户节点名称不得自动追加资源来源');
    }
});
$test('原生节点保持核心资源字段及动态倍率', function () use ($service, $user, $check) {
    $native = ServerService::getAvailableServers($user())[0];
    $expected = (new NodeResource($native))->toArray(Request::create('/'));
    $actual = $service->forUser($user())[0];
    unset($actual['source']);
    $check($actual === $expected);
    $check($actual['rate'] === 1.5);
});
$test('纯 Vox 套餐仍返回非空节点', function () use ($service, $user, $check) {
    DB::table('v2_server')->delete();
    $nodes = $service->forUser($user());
    $check(count($nodes) === 3 && $nodes[0]['id'] === 'vox-hk');
});
$test('没有 Vox 映射时仅返回原生节点', function () use ($service, $user, $check) {
    ExtPlanMapping::query()->delete();
    $check(array_column($service->forUser($user()), 'id') === [1]);
});
$test('停用映射或移除地区授权立即生效', function () use ($service, $user, $check) {
    ExtPlanMapping::query()->update(['enabled' => false]);
    $check(count($service->forUser($user())) === 1);
    ExtPlanMapping::query()->update(['enabled' => true, 'locations' => '[]']);
    $check(count($service->forUser($user())) === 1);
});
$test('封禁、到期及零套餐额度均不展示节点', function () use ($service, $user, $check) {
    foreach ([['banned' => 1], ['expired_at' => time() - 1], ['transfer_enable' => 0]] as $attributes) {
        $current = $user();
        $current->forceFill($attributes);
        $check($service->forUser($current) === []);
    }
});
$test('原生权限组、展示开关和节点额度过滤仍然生效', function () use ($service, $user, $check) {
    foreach ([['group_ids' => '["99"]'], ['show' => 0], ['transfer_enable' => 10, 'u' => 5, 'd' => 5]] as $attributes) {
        DB::table('v2_server')->where('id', 1)->update(array_merge([
            'group_ids' => '["2"]', 'show' => 1, 'transfer_enable' => 0, 'u' => 0, 'd' => 0,
        ], $attributes));
        $check(count($service->forUser($user())) === 3);
    }
});
$test('未配置供应商时保留原生节点', function () use ($user, $check) {
    $provider = new class extends ProviderService {
        public function getVoxProvider(): ExtProvider { throw new RuntimeException('未配置'); }
    };
    $service = new NodeListService(new PlanAccessManager(new EntitlementService($provider)), new UserService());
    $check(count($service->forUser($user())) === 1);
});
$test('扩展查询异常不影响原生节点', function () use ($user, $check) {
    $access = new class extends PlanAccessManager {
        public function __construct() {}
        public function resolveAccess(?User $user): ?array { throw new RuntimeException('模拟扩展故障'); }
    };
    $check(count((new NodeListService($access, new UserService()))->forUser($user())) === 1);
});
$test('列表白名单不泄露主机、UUID、密码、私钥或协议配置', function () use ($service, $user, $check) {
    $json = json_encode($service->forUser($user()), JSON_THROW_ON_ERROR);
    foreach (['host', 'port', 'password', 'uuid', 'private_key', 'protocol_settings', 'server_key', 'api_key'] as $key) {
        $check(!str_contains($json, '"' . $key . '":'), '发现敏感字段：' . $key);
    }
    $check(!str_contains($json, 'fixture_private_key') && !str_contains($json, $user()->uuid));
});
$test('控制器响应结构正确且禁止缓存，忽略过期 ETag', function () use ($service, $user, $check) {
    $request = Request::create('/api/v1/provider-bridge/nodes', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => '*']);
    $request->setUserResolver(fn () => $user());
    $response = (new NodeController($service))->index($request);
    $check($response->getStatusCode() === 200);
    $check(count(json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data']) === 4);
    $check($response->headers->get('Cache-Control') === 'no-store, private');
    $check(!$response->headers->has('ETag'));
});
$test('控制器重读用户状态，不接受请求中的旧套餐信息', function () use ($service, $user, $check) {
    $oldUser = $user();
    DB::table('v2_user')->where('id', 1)->update(['banned' => 1]);
    $request = Request::create('/api/v1/provider-bridge/nodes');
    $request->setUserResolver(fn () => $oldUser);
    $response = (new NodeController($service))->index($request);
    $check(json_decode($response->getContent(), true)['data'] === []);
});
$test('真实路由执行用户认证且忽略查询参数中的其他用户 ID', function () use ($app, $service, $user, $check) {
    // 路由收集中间件时会先实例化控制器，须在此之前绑定隔离测试服务。
    $app->instance(NodeListService::class, $service);
    $request = Request::create('/api/v1/provider-bridge/nodes?user_id=999');
    $route = $app['router']->getRoutes()->match($request);
    $check($route->getActionName() === NodeController::class . '@index');
    $check(in_array('user', $route->gatherMiddleware(), true));
    $app->instance('request', $request);
    // HTTP 请求中两个守卫从同一登录凭证解析用户；命令行测试显式提供相同用户。
    Auth::guard('sanctum')->setUser($user());
    Auth::guard()->setUser($user());
    $response = $app['router']->dispatch($request);
    $check($response->getStatusCode() === 200, '路由返回状态：' . $response->getStatusCode() . '，响应：' . $response->getContent());
    $ids = array_column(json_decode($response->getContent(), true)['data'], 'id');
    $check($ids === [1, 'vox-hk', 'vox-wireguard-hk', 'vox-jp'], '路由节点 ID：' . json_encode($ids));
});
$test('整条节点展示链路未发出上游 HTTP 请求', function () use ($service, $user, $check) {
    $service->forUser($user());
    $check(Http::recorded()->isEmpty(), '节点展示不应请求上游');
});

echo '节点展示回归：' . $passed . ' 组通过，' . $failed . ' 组失败' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
