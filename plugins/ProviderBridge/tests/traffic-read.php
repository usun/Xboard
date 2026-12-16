<?php

/** 在发布镜像运行；所有写入隔离在 SQLite 内存库，不访问上游。 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Plugin\ProviderBridge\Controllers\User\TrafficController;
use Plugin\ProviderBridge\Controllers\Admin\MonitoringCrudController;
use Plugin\ProviderBridge\Controllers\Admin\TrafficPageController;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtTrafficRecord;
use Plugin\ProviderBridge\Models\ExtTrafficSnapshot;
use Plugin\ProviderBridge\Models\ExtTrafficSyncState;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;
use Plugin\ProviderBridge\Services\EntitlementService;
use Plugin\ProviderBridge\Services\ProviderService;
use Plugin\ProviderBridge\Protocols\SubscriptionQuota;
use Plugin\ProviderBridge\Services\TrafficManager;
use Plugin\ProviderBridge\Services\TrafficReadService;

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'],
    'session.driver' => 'array', 'logging.default' => 'null',
]);
DB::purge('sqlite');
Cache::forgetDriver();
Http::preventStrayRequests();
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
Schema::create('v2_user', function (Blueprint $table) {
    $table->id();
    $table->string('email')->nullable();
    $table->boolean('is_admin')->default(false);
    foreach (['u', 'd', 'transfer_enable', 'last_reset_at', 'next_reset_at', 'created_at', 'updated_at', 'expired_at', 'banned', 'plan_id'] as $column) {
        $table->bigInteger($column)->nullable();
    }
});
Schema::create('v2_stat_user', function (Blueprint $table) {
    $table->id();
    foreach (['user_id', 'u', 'd', 'record_at', 'created_at', 'updated_at'] as $column) $table->bigInteger($column);
    $table->string('record_type');
    $table->float('server_rate');
});
foreach ([
    '2026_12_01_000001_create_ext_providers_table.php' => 'CreateExtProvidersTable',
    '2026_12_01_000002_create_ext_user_bindings_table.php' => 'CreateExtUserBindingsTable',
    '2026_12_01_000006_create_ext_traffic_snapshots_table.php' => 'CreateExtTrafficSnapshotsTable',
    '2026_12_01_000007_create_ext_traffic_records_table.php' => 'CreateExtTrafficRecordsTable',
    '2026_12_06_000010_create_ext_traffic_sync_states_table.php' => 'CreateExtTrafficSyncStatesTable',
] as $file => $class) {
    require dirname(__DIR__) . '/database/migrations/' . $file;
    (new $class())->up();
}
$start = now()->subDays(3)->startOfDay()->timestamp;
$end = now()->addDays(27)->timestamp;
DB::table('v2_user')->insert([
    'id' => 1, 'email' => 'first@example.test', 'u' => 100, 'd' => 200, 'transfer_enable' => 10000, 'created_at' => $start,
    'last_reset_at' => $start, 'next_reset_at' => $end, 'banned' => 0, 'plan_id' => 1,
]);
ExtProvider::query()->create(['id' => 1, 'code' => 'vox', 'name' => '测试供应商', 'base_url' => 'https://traffic.example.invalid']);
ExtUserBinding::query()->create(['provider_id' => 1, 'xboard_user_id' => 1, 'external_id' => 'fixture-hidden-account', 'status' => 'active']);
$date = gmdate('Y-m-d');
$daily = static function (string $day, int $total = 700, int $user = 1) {
    return ExtTrafficRecord::query()->create([
        'provider_id' => 1, 'xboard_user_id' => $user, 'external_id' => 'fixture-hidden-account',
        'traffic_date' => $day, 'up_bytes' => min(100, $total), 'down_bytes' => max(0, $total - 100),
        'total_bytes' => $total, 'locations' => ['fixture-hidden-location' => 1],
    ]);
};
$state = static function (array $extra = []) use ($start, $end) {
    return ExtTrafficSyncState::query()->create(array_merge([
        'provider_id' => 1, 'xboard_user_id' => 1, 'status' => 'success',
        'attempted_at' => now(), 'succeeded_at' => now(), 'vox_used_bytes' => 700,
        'vox_month_used_bytes' => 900, 'cycle_started_at' => $start, 'cycle_ends_at' => $end,
        'cycle_fallback_to_month' => false,
    ], $extra));
};
$service = new TrafficReadService();
$user = static fn () => User::findOrFail(1);
$check = static function (bool $ok, string $message = '断言失败'): void { if (!$ok) throw new RuntimeException($message); };
$passed = $failed = 0;
$test = static function (string $name, callable $run) use (&$passed, &$failed): void {
    DB::beginTransaction();
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::preventStrayRequests();
    Http::fake([]);
    try {
        $run(); $passed++; echo '通过：' . $name . PHP_EOL;
    } catch (Throwable $e) {
        $failed++; echo '失败：' . $name . '：' . get_class($e) . '：' . $e->getMessage() . PHP_EOL;
    } finally {
        DB::rollBack();
        \Carbon\CarbonImmutable::setTestNow();
    }
};
$test('纯 Vox 日记录保留 UTC 日期并展示已有用量', function () use ($service, $user, $daily, $date, $state, $check) {
    $daily($date); $state(); $result = $service->forUser($user());
    $check(count($result['records']) === 1);
    $check($result['records'][0]['date'] === $date && $result['records'][0]['timezone'] === 'UTC');
    $check($result['period_totals']['vox']['total_bytes'] === 700);
    $check($result['summary']['remaining_bytes'] === 9000);
    $public = $service->forCustomer($user());
    $check($public['period_total']['total_bytes'] === 700 && count($public['records']) === 1);
    $check($public['records'][0]['date'] === $date && $public['summary']['remaining_bytes'] === 9000);
});
$test('真实原生统计任务已计倍率，读取不再乘；同时排除月汇总', function () use ($service, $user, $check) {
    foreach ([2.0, 0.5, 0.0] as $rate) {
        (new \App\Jobs\StatUserJob(['rate' => $rate], [1 => [100, 200]], 'vless'))->handle();
    }
    (new \App\Jobs\StatUserJob(['rate' => 2], [1 => [100, 200]], 'vless', 'm'))->handle();
    $result = $service->forUser($user(), 30, 'native');
    $check(count($result['records']) === 3);
    $check($result['period_totals']['native']['total_bytes'] === 750);
    $check(in_array(0.0, array_column($result['records'], 'server_rate'), true));
    $public = $service->forCustomer($user());
    $check(count($public['records']) === 1 && $public['period_total']['total_bytes'] === 750);
});
$test('纯原生用户无 Vox 绑定无需等待 Vox，额度取实时原生计数', function () use ($service, $user, $check) {
    ExtUserBinding::query()->delete();
    $summary = $service->summary($user());
    $check($summary['available'] && $summary['remaining_bytes'] === 9700 && $summary['sync'] === []);
    $public = $service->summaryForCustomer($user());
    $check($public['available'] && $public['remaining_bytes'] === 9700 && $public['status'] === 'success');
    $check($public['updated_at'] === null && !array_key_exists('sync', $public));
});
$test('混合来源分别聚合，其他用户记录不可见', function () use ($service, $user, $daily, $date, $check) {
    $daily($date); $daily($date, 9999, 2);
    (new \App\Jobs\StatUserJob(['rate' => 2], [1 => [100, 200], 2 => [9999, 9999]], 'vless'))->handle();
    $result = $service->forUser($user());
    $check(count($result['records']) === 2);
    $check($result['period_totals']['native']['total_bytes'] === 600 && $result['period_totals']['vox']['total_bytes'] === 700);
    $check($service->forUser($user(), 30, 'vox')['period_totals']['vox']['total_bytes'] === 700);
});
$test('查询自然日范围跨月，缺失日为 null 而非零', function () use ($service, $user, $daily, $check) {
    $old = gmdate('Y-m-d', time() - 35 * 86400); $daily($old);
    $check($service->forUser($user(), 30)['records'] === []);
    $result = $service->forUser($user(), 90, 'vox');
    $check(count($result['records']) === 1 && count($result['trend'][0]['points']) === 90);
    $check($result['trend'][0]['points'][0]['total_bytes'] === null);
});
$test('上海月初与 UTC 月末使用各自来源的日期窗口', function () use ($service, $user, $daily, $check) {
    \Carbon\CarbonImmutable::setTestNow(new \DateTimeImmutable('2026-12-01T00:05:00+08:00'));
    $daily('2026-11-30');
    $result = $service->forUser($user(), 1);
    $check($result['ranges']['native']['start_date'] === '2026-12-01');
    $check($result['ranges']['vox']['start_date'] === '2026-11-30');
    $check($result['records'][0]['date'] === '2026-11-30');
});
$test('账期重置不复用旧采样，下一次同账期采样后恢复摘要', function () use ($service, $user, $state, $check) {
    $sample = $state();
    $current = $user(); $current->last_reset_at = time() - 60;
    $summary = $service->summary($current);
    $check(!$summary['available'] && $summary['remaining_bytes'] === null);
    $sample->update(['cycle_started_at' => $current->last_reset_at, 'vox_used_bytes' => 0]);
    $check($service->summary($current)['remaining_bytes'] === 9700);
});
$test('月用量降级标记、失败状态和过期状态均不掩盖', function () use ($service, $user, $state, $check) {
    $sample = $state(['cycle_fallback_to_month' => true, 'status' => 'failed']);
    $summary = $service->summary($user());
    $check($summary['basis'] === 'utc_month_fallback' && $summary['sync'][0]['status'] === 'failed');
    $check($summary['remaining_bytes'] === 9000);
    $sample->update(['status' => 'success', 'succeeded_at' => now()->subHour()]);
    $check($service->summary($user())['sync'][0]['status'] === 'stale');
});
$test('从未采样与不限流量分别表达，不捏造剩余额度', function () use ($service, $user, $check) {
    $summary = $service->summary($user());
    $check(!$summary['available'] && $summary['sync'][0]['status'] === 'never_synced');
    $current = $user(); $current->transfer_enable = 0;
    $summary = $service->summary($current);
    $check($summary['unlimited'] && $summary['remaining_bytes'] === null);
});
$test('历史快照只在账期一致时回退且注明旧样本', function () use ($service, $user, $start, $end, $check) {
    ExtTrafficSnapshot::query()->create([
        'provider_id' => 1, 'xboard_user_id' => 1, 'external_id' => 'fixture-hidden-account',
        'quota_bytes' => 10000, 'self_used_bytes' => 0, 'vox_used_bytes' => 700, 'vox_month_used_bytes' => 900,
        'remaining_bytes' => 9300, 'action' => 'noop', 'sampled_at' => now(),
        'cycle_started_at' => (new \DateTimeImmutable())->setTimestamp($start),
        'cycle_ends_at' => (new \DateTimeImmutable())->setTimestamp($end),
    ]);
    $summary = $service->summary($user());
    $check($summary['basis'] === 'legacy_snapshot' && $summary['remaining_bytes'] === 9000);
});
$test('到期用户可读本人历史，响应不含上游账号或位置明细', function () use ($service, $user, $daily, $date, $check) {
    $daily($date); $current = $user(); $current->expired_at = time() - 1;
    $result = $service->forUser($current);
    $check(count($result['records']) === 1);
    $json = json_encode($result);
    $check(!str_contains($json, 'fixture-hidden') && !str_contains($json, 'external_id'));
    $check(Http::recorded()->isEmpty());
});
$test('用户投影按账单日期归并不同来源与倍率，后台分账保持不变', function () use ($service, $user, $daily, $date, $state, $check) {
    \Carbon\CarbonImmutable::setTestNow(new \DateTimeImmutable(now()->toDateString() . 'T12:00:00+08:00'));
    $daily(now()->toDateString()); $state();
    foreach ([2.0, 0.5, 0.0] as $rate) {
        (new \App\Jobs\StatUserJob(['rate' => $rate], [1 => [100, 200]], 'vless'))->handle();
    }
    $internal = $service->forUser($user());
    $public = $service->forCustomer($user());
    $check(count($internal['records']) === 4 && count($public['records']) === 1, json_encode($public['records']));
    $check($public['records'][0]['total_bytes'] === 1450, json_encode($public['records']));
    $check($public['records'][0]['u'] === 350 && $public['records'][0]['d'] === 1100, json_encode($public['records']));
    $check($public['period_total']['total_bytes'] === 1450 && count($public['trend']) === 30);
    $check($public['summary']['remaining_bytes'] === 9000);
    $json = json_encode($public);
    foreach (['vox', 'native', 'provider', 'source', 'server_rate', 'timezone', 'self_used', 'sync', 'fallback', 'external_id'] as $private) {
        $check(!str_contains(strtolower($json), $private), '用户响应泄露内部字段：' . $private);
    }
    $check(isset($internal['period_totals']['native'], $internal['period_totals']['vox']));
    $check(Http::recorded()->isEmpty());
});
$test('统一账单窗口跨日跨月不移动日期，缺失日与零用量分别保留', function () use ($service, $user, $daily, $check) {
    \Carbon\CarbonImmutable::setTestNow(new \DateTimeImmutable('2026-12-01T00:05:00+08:00'));
    $daily('2026-11-30', 700); $daily('2026-11-29', 0);
    $one = $service->forCustomer($user(), 1);
    $check($one['records'] === [] && $one['trend'][0]['total_bytes'] === null);
    $report = $service->forCustomer($user(), 7);
    $points = array_column($report['trend'], 'total_bytes', 'date');
    $check(count($points) === 7 && $points['2026-11-29'] === 0 && $points['2026-11-30'] === 700 && $points['2026-12-01'] === null);
    $check($report['range']['start_date'] === '2026-11-25' && $report['range']['end_date'] === '2026-12-01');
});
$test('用户摘要使用通用估算和更新状态，内部保留供应商失败原因分类', function () use ($service, $user, $state, $check) {
    $sample = $state(['cycle_fallback_to_month' => true, 'status' => 'failed']);
    $public = $service->summaryForCustomer($user());
    $check($public['accuracy'] === 'estimated' && $public['status'] === 'delayed');
    $check($public['remaining_bytes'] === 9000 && $public['updated_at'] !== null);
    $check($service->summary($user())['basis'] === 'utc_month_fallback');
    $sample->update(['cycle_started_at' => 1]);
    $public = $service->summaryForCustomer($user());
    $check($public['status'] === 'pending' && !$public['available'] && $public['remaining_bytes'] === null);
});
$test('真实路由带用户认证、忽略其他用户 ID、禁止缓存并校验参数', function () use ($app, $user, $daily, $date, $check) {
    $daily($date);
    foreach (['traffic?days=30&user_id=2' => 200, 'traffic/summary?user_id=2' => 200,
        'traffic?days=0' => 422, 'traffic?days=91' => 422, 'traffic?source=invalid' => 422, 'traffic?source=vox' => 422] as $uri => $status) {
        $request = Request::create('/api/v1/provider-bridge/' . $uri, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $route = $app['router']->getRoutes()->match($request);
        $check(in_array('user', $route->gatherMiddleware(), true));
        $app->instance('request', $request);
        Auth::guard('sanctum')->setUser($user()); Auth::guard()->setUser($user());
        try { $response = $app['router']->dispatch($request); }
        catch (\Illuminate\Validation\ValidationException $e) { $check($status === 422); continue; }
        $check($response->getStatusCode() === $status, $response->getContent());
        if ($status === 200) {
            $check($response->headers->get('Cache-Control') === 'no-store, private');
            foreach (['vox', 'native', 'provider_id', 'self_used_bytes', 'source', 'external_id'] as $private) {
                $check(!str_contains(strtolower($response->getContent()), $private));
            }
        }
        if (str_starts_with($uri, 'traffic?days=30')) {
            $check(count(json_decode($response->getContent(), true)['data']['records']) === 1);
        }
    }
});

$test('管理端邮箱查询保留最近快照、分页、来源分账及已删除用户记录', function () use ($check) {
    DB::table('v2_user')->insert(['id' => 2, 'email' => 'second@example.test']);
    foreach ([1, 1, 2, 99] as $id) {
        ExtTrafficSnapshot::query()->create(['provider_id' => 1, 'xboard_user_id' => $id,
            'external_id' => 'hidden-' . $id, 'quota_bytes' => 10000, 'self_used_bytes' => 300,
            'vox_used_bytes' => 700, 'remaining_bytes' => 9000]);
    }
    $controller = new MonitoringCrudController();
    $response = $controller->trafficList(Request::create('/', 'GET', ['email' => 'first@']));
    $result = $response->getData(true);
    $check($result['total'] === 1 && count($result['data']) === 1);
    $check($result['data'][0]['email'] === 'first@example.test' && $result['data'][0]['id'] === 2);
    $check(isset($result['data'][0]['self_used'], $result['data'][0]['vox_used']));
    $check($response->headers->get('Cache-Control') === 'no-store, private');
    $result = $controller->trafficList(Request::create('/', 'GET', ['search' => 'second@']))->getData(true);
    $check($result['total'] === 1 && $result['data'][0]['xboard_user_id'] === 2);
    $result = $controller->trafficList(Request::create('/', 'GET', ['search' => 'hidden-2']))->getData(true);
    $check($result['total'] === 1 && $result['data'][0]['email'] === 'second@example.test');
    $check($result['data'][0]['external_id'] === 'hidden-2');
    $result = $controller->trafficList(Request::create('/', 'GET', ['current' => 2, 'pageSize' => 1]))->getData(true);
    $check($result['total'] === 3 && $result['data'][0]['email'] === 'second@example.test');
    $result = $controller->trafficList(Request::create('/', 'GET', ['email' => 'missing@']))->getData(true);
    $check($result['total'] === 0 && $result['data'] === []);
    $result = $controller->trafficList(Request::create('/'))->getData(true);
    $check($result['data'][0]['email'] === null && $result['data'][0]['xboard_user_id'] === 99);
});
$test('管理列表跨 1 GiB 边界时配额和剩余保持相同单位', function () use ($check) {
    ExtTrafficSnapshot::query()->create(['provider_id' => 1, 'xboard_user_id' => 1,
        'external_id' => 'unit-boundary', 'quota_bytes' => 1073741824, 'self_used_bytes' => 0,
        'vox_used_bytes' => 14242426, 'vox_month_used_bytes' => 14242426,
        'remaining_bytes' => 1059499398]);
    $row = (new MonitoringCrudController())->trafficList(Request::create('/', 'GET', ['search' => 'unit-boundary']))->getData(true)['data'][0];
    $check($row['quota'] === '1.000 GiB' && $row['remaining'] === '0.987 GiB');
    foreach (['self_used', 'vox_used', 'vox_month_used'] as $key) {
        $check(str_ends_with($row[$key], ' GiB'));
    }
});
$test('管理员明细与指定用户公共统计一致，不受其他用户参数影响', function () use ($service, $user, $daily, $date, $state, $check) {
    $daily($date); $daily($date, 9999, 2); $state();
    $controller = new TrafficPageController();
    foreach ([7, 30, 90] as $days) {
        $response = $controller->detail(Request::create('/', 'GET', ['days' => $days, 'user_id' => 2]), 1, $service);
        $result = $response->getData(true)['data'];
        $check($result['user'] === ['id' => 1, 'email' => 'first@example.test']);
        $check($result['traffic'] === $service->forCustomer($user(), $days));
        $check($result['traffic']['period_total']['total_bytes'] === 700 && count($result['traffic']['trend']) === $days);
        $check($response->headers->get('Cache-Control') === 'no-store, private');
    }
    $check(Http::recorded()->isEmpty());
});
$test('管理员明细路由拒绝普通用户，校验范围和不存在用户', function () use ($app, $user, $check) {
    $secure = trim((string) admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))), '/');
    $prefix = '/api/v2/' . $secure . '/plugin/provider-bridge/traffic/';
    foreach (['list' => 200, 'users/1?days=30' => 200, 'users/1?days=8' => 422, 'users/999' => 404] as $path => $status) {
        $request = Request::create($prefix . $path, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $app->instance('request', $request);
        $route = $app['router']->getRoutes()->match($request);
        $check(in_array('admin', $route->gatherMiddleware(), true));
        $admin = $user(); $admin->is_admin = true;
        Auth::guard('sanctum')->setUser($admin); Auth::guard()->setUser($admin);
        try { $response = $app['router']->dispatch($request); $check($response->getStatusCode() === $status); }
        catch (\Illuminate\Validation\ValidationException) { $check($status === 422); }
        catch (\Illuminate\Database\Eloquent\ModelNotFoundException) { $check($status === 404); }
    }
    foreach (['list', 'users/1'] as $path) {
        $request = Request::create($prefix . $path, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $app->instance('request', $request);
        Auth::guard('sanctum')->setUser($user()); Auth::guard()->setUser($user());
        $check($app['router']->dispatch($request)->getStatusCode() === 403);
    }
});

// 同步测试复用实际 TrafficManager，HTTP 被测试桩隔离。
$provider = new class extends ProviderService {
    public function getVoxProvider(): ExtProvider { return ExtProvider::findOrFail(1); }
    public function getVoxClient(): VoxClient { return new VoxClient('fixture-key', 'https://traffic.example.invalid', 1, 1); }
    public function trafficSafetyMargin(): float { return 0.95; }
};
$entitlement = new class($provider) extends EntitlementService {
    public function resolve(?User $user): ?ExtPlanMapping { return new ExtPlanMapping(); }
    public function resolveBase(?User $user): ?ExtPlanMapping { return new ExtPlanMapping(); }
};
$manager = new TrafficManager($provider, $entitlement);
$test('重复同步覆盖日计数且持久化每次成功采样，读取不写库也不请求上游', function () use ($manager, $service, $user, $check, $date, $start) {
    Http::fake(['*' => Http::response([
        'daily' => [
            ['date' => gmdate('Y-m-d', $start), 'total_bytes' => 0],
            ['date' => $date, 'up_bytes' => 100, 'down_bytes' => 600, 'total_bytes' => 700],
        ], 'month' => ['total_bytes' => 900],
    ])]);
    $manager->syncUser($user()); $manager->syncUser($user());
    $check(ExtTrafficRecord::query()->sum('total_bytes') === 700);
    $check(ExtTrafficSyncState::query()->count() === 1);
    $check($service->summary($user())['remaining_bytes'] === 9000);
    $before = Http::recorded()->count(); $writes = [];
    DB::listen(static function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) $writes[] = $query->sql;
    });
    $service->forUser($user()); $service->forCustomer($user());
    $check(Http::recorded()->count() === $before && $writes === []);
});
$test('采样失败保留上次成功用量和时间，失败状态持久化', function () use ($manager, $service, $user, $state, $check) {
    $sample = $state(); $before = $sample->succeeded_at->timestamp;
    Http::fake(['*' => Http::response(['detail' => 'fixture_error'], 400)]);
    try { $manager->syncUser($user()); throw new RuntimeException('应抛出采样异常'); }
    catch (\Plugin\ProviderBridge\Exceptions\VoxApiException) {}
    $sample->refresh();
    $check($sample->status === 'failed' && $sample->succeeded_at->timestamp === $before && $sample->vox_used_bytes === 700);
    $check($service->summary($user())['remaining_bytes'] === 9000);
});
$test('明细覆盖不足时同步降级与只读摘要口径一致', function () use ($manager, $service, $user, $date, $check) {
    Http::fake(['*' => Http::response(['daily' => [['date' => $date, 'total_bytes' => 700]], 'month' => ['total_bytes' => 900]])]);
    $result = $manager->syncUser($user());
    $summary = $service->summary($user());
    $check($result['cycle_fallback_to_month'] && $summary['basis'] === 'utc_month_fallback');
    $check($result['remaining_bytes'] === $summary['remaining_bytes']);
});
$test('限额调整失败仍保留成功采样和日记录供页面读取', function () use ($manager, $service, $user, $date, $start, $check) {
    Http::fake(static function ($request) use ($date, $start) {
        if ($request->method() === 'PATCH') return Http::response(['detail' => 'fixture_limit_error'], 400);
        return Http::response([
            'daily' => [
                ['date' => gmdate('Y-m-d', $start), 'total_bytes' => 0],
                ['date' => $date, 'up_bytes' => 100, 'down_bytes' => 600, 'total_bytes' => 700],
            ], 'month' => ['total_bytes' => 900],
        ]);
    });
    try { $manager->syncUser($user()); throw new RuntimeException('应抛出限额调整异常'); }
    catch (\Plugin\ProviderBridge\Exceptions\VoxApiException) {}
    $sample = ExtTrafficSyncState::query()->firstOrFail();
    $check($sample->status === 'success' && $sample->succeeded_at !== null && $sample->vox_used_bytes === 700);
    $check(ExtTrafficRecord::query()->sum('total_bytes') === 700);
    $summary = $service->summary($user());
    $check($summary['available'] && $summary['remaining_bytes'] === 9000 && $summary['sync'][0]['status'] === 'success');
    $check(Http::recorded(static fn ($request) => $request->method() === 'PATCH')->count() === 1);
});

// 订阅头与用户端流量接口共用同一口径：total=quota，客户端剩余=remaining_bytes。
$test('订阅头把 Vox 用量折算进已用量，剩余与用户端接口一致', function () use ($service, $user, $state, $check) {
    $state();
    $target = $user();
    SubscriptionQuota::apply($target);
    // 折算后自行用同一用户对象再算会重复计入 Vox，须复用订阅请求内的摘要。
    $summary = SubscriptionQuota::summary($target);
    // 原生 u=100、d=200，Vox 700：download 吸收共享差额，自有用量不变。
    $check($target->u === 100 && $target->d === 900, '自有用量折算错误');
    $check($summary['remaining_bytes'] === 9000);
    $values = SubscriptionQuota::headerValues(
        ['available' => true, 'unlimited' => false, 'total_used_bytes' => $summary['total_used_bytes']],
        (int) $target->u, (int) $target->d, (int) $target->transfer_enable
    );
    $check($values['total'] === 10000 && $values['total'] - $values['upload'] - $values['download'] === 9000);
});
$test('账期未同步时保留原生订阅头，不伪造剩余', function () use ($user, $state, $start, $check) {
    $state(['cycle_started_at' => $start - 86400]);
    $target = $user();
    SubscriptionQuota::apply($target);
    $check($target->d === 200, '新账期未同步不应并入旧用量');
});
$test('额度耗尽时订阅头剩余收敛为 0，无限额度保持原生值', function () use ($user, $state, $check) {
    $state();
    \Illuminate\Support\Facades\DB::table('v2_user')->where('id', 1)->update(['transfer_enable' => 800]);
    $exhausted = $user();
    SubscriptionQuota::apply($exhausted);
    $check($exhausted->u === 100 && $exhausted->d === 700, '超额已用量应收敛到额度内');
    \Illuminate\Support\Facades\DB::table('v2_user')->where('id', 1)->update(['transfer_enable' => 0]);
    $unlimited = $user();
    SubscriptionQuota::apply($unlimited);
    $check($unlimited->d === 200, '无限额度不应改写原生值');
});

echo '流量回归：' . $passed . ' 组通过，' . $failed . ' 组失败' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
