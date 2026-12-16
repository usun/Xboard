<?php

/** 在发布镜像运行；SQLite 内存库与假队列，不访问上游。 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Plugin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Plugin\ProviderBridge\Jobs\ProcessVoxWebhook;
use Plugin\ProviderBridge\Jobs\SyncOrderToVox;
use Plugin\ProviderBridge\Jobs\SyncTraffic;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtSyncLog;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Models\ExtWebhookEvent;
use Plugin\ProviderBridge\Services\ProviderService;
use Plugin\ProviderBridge\Services\WebhookHandler;

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'],
    'session.driver' => 'array', 'logging.default' => 'null',
]);
DB::purge('sqlite');
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

Schema::create('v2_plugins', function (Blueprint $table) {
    $table->id();
    $table->string('code');
    $table->string('name')->nullable();
    $table->boolean('is_enabled')->default(false);
    $table->text('config')->nullable();
    $table->timestamps();
});
Schema::create('v2_order', function (Blueprint $table) {
    $table->id();
    $table->bigInteger('user_id');
    $table->bigInteger('plan_id');
    $table->integer('type')->default(1);
    $table->integer('status')->default(0);
    $table->bigInteger('created_at')->nullable();
    $table->bigInteger('updated_at')->nullable();
});

foreach ([
    '2026_12_01_000001_create_ext_providers_table.php' => 'CreateExtProvidersTable',
    '2026_12_01_000002_create_ext_user_bindings_table.php' => 'CreateExtUserBindingsTable',
    '2026_12_01_000003_create_ext_plan_mappings_table.php' => 'CreateExtPlanMappingsTable',
    '2026_12_01_000005_create_ext_sync_logs_table.php' => 'CreateExtSyncLogsTable',
    '2026_12_01_000008_create_ext_webhook_events_table.php' => 'CreateExtWebhookEventsTable',
    '2026_12_06_000013_add_last_event_at_to_ext_user_bindings.php' => 'AddLastEventAtToExtUserBindings',
] as $file => $class) {
    require dirname(__DIR__) . '/database/migrations/' . $file;
    (new $class())->up();
}

ExtPlanMapping::query()->create([
    'provider_id' => 1, 'plan_id' => 7, 'locations' => ['hk'], 'protocols' => ['vless'],
    'max_devices' => 1, 'enabled' => true,
]);

ExtProvider::query()->create([
    'id' => 1, 'code' => 'vox', 'name' => '测试供应商',
    'base_url' => 'https://webhook.example.invalid', 'api_key' => 'fixture_key', 'status' => 'active',
]);
Plugin::query()->create([
    'code' => ProviderService::PLUGIN_CODE, 'name' => 'ProviderBridge', 'is_enabled' => true,
]);

$dispatcher = new class($app) extends Illuminate\Bus\Dispatcher {
    public array $captured = [];

    public function dispatch($command)
    {
        $this->captured[] = $command;
    }
};
$app->instance(Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);
$app->instance('Illuminate\Contracts\Bus\Dispatcher', $dispatcher);

$handler = new WebhookHandler(new ProviderService());
$binding = ExtUserBinding::query()->create([
    'provider_id' => 1, 'xboard_user_id' => 1, 'external_id' => 'xboard-u1', 'status' => 'active',
]);

$event = static function (string $type, ?string $created, string $id): ExtWebhookEvent {
    $payload = [
        'id' => $id,
        'type' => $type,
        'data' => ['user' => ['external_id' => 'xboard-u1']],
    ];

    if ($created !== null) {
        $payload['created'] = $created;
    }

    return ExtWebhookEvent::query()->create([
        'provider_id' => 1,
        'event_id' => $id,
        'event_type' => $type,
        'status' => ExtWebhookEvent::STATUS_PENDING,
        'payload' => $payload,
        'received_at' => now(),
    ]);
};

$reset = static function () use ($binding): void {
    ExtUserBinding::query()->whereKey($binding->id)->update([
        'status' => 'active', 'last_event_at' => null, 'last_synced_at' => null,
    ]);
    ExtWebhookEvent::query()->delete();
};

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $message = '断言失败'): void {
    if (!$ok) throw new RuntimeException($message);
};
$test = static function (string $name, callable $run) use (&$passed, &$failed, $reset, $dispatcher): void {
    $reset();
    $dispatcher->captured = [];
    try {
        $run();
        $passed++;
        echo '通过：' . $name . PHP_EOL;
    } catch (Throwable $e) {
        $failed++;
        echo '失败：' . $name . '：' . get_class($e) . '：' . $e->getMessage() . PHP_EOL;
    }
};

$test('较旧事件不覆盖较新状态', function () use ($handler, $binding, $event, $check, $dispatcher) {
    $handler->process($event('user.resumed', '2026-12-01T10:00:00Z', 'e-new')->id);
    $check($binding->fresh()->status === ExtUserBinding::STATUS_ACTIVE);
    $check($binding->fresh()->last_event_at !== null);
    $dispatcher->captured = [];

    $stale = $event('user.suspended', '2026-12-01T09:00:00Z', 'e-old');
    $handler->process($stale->id);

    $check($stale->fresh()->status === ExtWebhookEvent::STATUS_IGNORED, '旧事件应标记为忽略');
    $check($binding->fresh()->status === ExtUserBinding::STATUS_ACTIVE, '旧事件不得暂停用户');
    $check($dispatcher->captured === [], '旧事件不得派发业务任务');
});

$test('较新事件正常落库并暂停用户', function () use ($handler, $binding, $event, $check) {
    $handler->process($event('user.resumed', '2026-12-01T10:00:00Z', 'e1')->id);
    $handler->process($event('user.suspended', '2026-12-01T11:00:00Z', 'e2')->id);

    $check($binding->fresh()->status === ExtUserBinding::STATUS_SUSPENDED);
});

$test('流量触顶事件派发共享额度重算', function () use ($handler, $binding, $event, $check, $dispatcher) {
    $handler->process($event('user.resumed', '2026-12-01T10:00:00Z', 'e1')->id);
    $dispatcher->captured = [];
    $handler->process($event('user.traffic_limit_reached', '2026-12-01T11:30:00Z', 'e2')->id);

    $check($binding->fresh()->status === ExtUserBinding::STATUS_SUSPENDED);
    $check(count($dispatcher->captured) === 1 && $dispatcher->captured[0] instanceof SyncTraffic);
});

$test('缺少事件时间时保持原有处理行为', function () use ($handler, $binding, $event, $check) {
    $handler->process($event('user.suspended', null, 'e1')->id);

    $check($binding->fresh()->status === ExtUserBinding::STATUS_SUSPENDED, '缺少时间的事件仍应暂停用户');
    $check($binding->fresh()->last_event_at === null, '缺少时间的事件不得写入 last_event_at');
});

$test('插件停用后 Webhook 任务跳过业务动作', function () use ($handler, $event, $check) {
    Plugin::query()->where('code', ProviderService::PLUGIN_CODE)->update(['is_enabled' => false]);
    $pending = $event('user.suspended', '2026-12-01T11:00:00Z', 'e1');

    (new ProcessVoxWebhook((int) $pending->id))->handle($handler);

    $check($pending->fresh()->status === ExtWebhookEvent::STATUS_PENDING, '停用后事件应保持待处理');
    Plugin::query()->where('code', ProviderService::PLUGIN_CODE)->update(['is_enabled' => true]);
});

$test('积压扫描补派超时与失败事件', function () use ($check, $dispatcher) {
    ExtWebhookEvent::query()->create([
        'provider_id' => 1, 'event_id' => 'e-timeout', 'event_type' => 'user.updated',
        'status' => ExtWebhookEvent::STATUS_PENDING, 'received_at' => now()->subMinutes(30),
        'payload' => ['id' => 'e-timeout', 'type' => 'user.updated', 'created' => '2026-12-01T10:00:00Z'],
    ]);
    ExtWebhookEvent::query()->create([
        'provider_id' => 1, 'event_id' => 'e-failed', 'event_type' => 'user.updated',
        'status' => ExtWebhookEvent::STATUS_FAILED, 'attempts' => 2, 'received_at' => now(),
        'payload' => ['id' => 'e-failed', 'type' => 'user.updated', 'created' => '2026-12-01T10:00:00Z'],
    ]);

    Artisan::call('provider-bridge:scan-webhook-backlog', ['--minutes' => 5]);

    $check(count($dispatcher->captured) === 2, '应补派超时与失败事件：' . count($dispatcher->captured));
    foreach ($dispatcher->captured as $job) {
        $check($job instanceof ProcessVoxWebhook);
    }
});

$test('订单补扫只派发无成功同步记录的已完成订单', function () use ($check, $dispatcher) {
    $now = time();
    DB::table('v2_order')->insert([
        ['id' => 100, 'user_id' => 1, 'plan_id' => 7, 'type' => 1, 'status' => 3, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 101, 'user_id' => 1, 'plan_id' => 7, 'type' => 1, 'status' => 3, 'created_at' => $now, 'updated_at' => $now],
    ]);
    ExtSyncLog::query()->create([
        'task_type' => 'order_sync', 'task_key' => 'order:101:fp:abcdef', 'status' => ExtSyncLog::STATUS_SUCCESS,
        'attempts' => 1, 'context' => ['order_id' => 101], 'started_at' => now(), 'finished_at' => now(),
    ]);

    Artisan::call('provider-bridge:scan-pending-orders', ['--hours' => 24]);

    $orders = array_map(
        static fn ($job) => $job instanceof SyncOrderToVox ? $job->orderId : null,
        $dispatcher->captured
    );
    $check($orders === [100], '应只补派订单 100：' . json_encode($orders));
});

$test('供应商停用后聚合查询能力仍保留，配置交付关闭', function () use ($check) {
    ExtProvider::query()->whereKey(1)->update(['status' => 'disabled']);
    try {
        $response = (new \Plugin\ProviderBridge\Controllers\CapabilitiesController())
            ->index(\Illuminate\Http\Request::create('/'));
        $data = $response->getData(true)['data'];
        $check($data['enabled'] === true && $data['provider_active'] === false);
        $check($data['features']['nodes'] === true && $data['features']['traffic'] === true);
        $check($data['features']['config'] === false && $data['features']['devices'] === false);
    } finally {
        ExtProvider::query()->whereKey(1)->update(['status' => 'active']);
    }
});

$test('驱动注册在重复启动及客户端解析后仍生效', function () use ($check) {
    $plugin = new \Plugin\ProviderBridge\Plugin('provider_bridge');
    $plugin->boot();
    $registry = app(\Plugin\ProviderBridge\Services\ProviderRegistry::class);
    $client = new \Plugin\ProviderBridge\Providers\Vox\VoxClient('fixture_key', 'https://example.invalid', 5);
    $registry->register('fixture', static fn ($provider, $options) => $client);
    $plugin->boot();
    $check(app(\Plugin\ProviderBridge\Services\ProviderRegistry::class) === $registry);
    $provider = new ExtProvider(['code' => 'fixture']);
    $check((new ProviderService())->getClient($provider) === $client, '通用入口应复用已注册的驱动');
});

echo "Webhook 乱序、补偿及运行时能力回归：{$passed} 组通过，{$failed} 组失败。" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
