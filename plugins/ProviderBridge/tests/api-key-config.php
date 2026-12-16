<?php

/** 在发行镜像运行；SQLite 内存库，不访问上游。验证插件配置页 vox_api_key 自动转加密。 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Plugin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Services\ProviderService;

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
    $table->text('config')->nullable();
    $table->timestamps();
});
require dirname(__DIR__) . '/database/migrations/2026_12_01_000001_create_ext_providers_table.php';
(new CreateExtProvidersTable())->up();
require dirname(__DIR__) . '/database/migrations/2026_12_01_000009_add_webhook_secret_to_ext_providers_table.php';
(new AddWebhookSecretToExtProvidersTable())->up();

$passed = 0;
$failed = 0;
$check = static function (bool $cond, string $msg = '断言失败') {
    if (!$cond) throw new RuntimeException($msg);
};
$test = static function (string $name, callable $run) use (&$passed, &$failed): void {
    try {
        $run();
        $passed++;
        echo '通过：' . $name . PHP_EOL;
    } catch (Throwable $e) {
        $failed++;
        echo '失败：' . $name . '；' . get_class($e) . '；' . $e->getMessage() . PHP_EOL;
    }
};

$setConfig = static function (array $config) {
    Plugin::query()->updateOrCreate(
        ['code' => ProviderService::PLUGIN_CODE],
        ['name' => 'ProviderBridge', 'config' => json_encode($config, JSON_UNESCAPED_UNICODE)]
    );
};
$readConfig = static function (): array {
    $raw = Plugin::query()->where('code', ProviderService::PLUGIN_CODE)->value('config');
    return $raw ? (json_decode($raw, true) ?: []) : [];
};

$test('config.json 在 Vox API Base URL 下方声明了前端可渲染的连接字段', function () use ($check) {
    $json = json_decode(file_get_contents(dirname(__DIR__) . '/config.json'), true);
    $config = $json['config'];
    $keys = array_keys($config);
    // 管理端前端仅渲染 string/number/percentage/select/boolean/text/yaml/json；
    // 未知类型（如 password）会被前端直接跳过，字段不可见。密钥字段用 string，
    // 依靠保存后自动转加密并清空明文来避免长期明文留存。
    $renderable = ['string', 'number', 'percentage', 'select', 'boolean', 'text', 'yaml', 'json'];
    $check(isset($config['vox_api_key']), '缺少 vox_api_key');
    $check(in_array($config['vox_api_key']['type'] ?? null, $renderable, true), 'vox_api_key 类型前端不可渲染');
    $check(isset($config['vox_webhook_secret']), '缺少 vox_webhook_secret');
    $check(in_array($config['vox_webhook_secret']['type'] ?? null, $renderable, true), 'vox_webhook_secret 类型前端不可渲染');
    $basePos = array_search('vox_api_base_url', $keys, true);
    $keyPos = array_search('vox_api_key', $keys, true);
    $secretPos = array_search('vox_webhook_secret', $keys, true);
    $check($keyPos === $basePos + 1, 'vox_api_key 未紧跟 vox_api_base_url');
    $check($secretPos === $keyPos + 1, 'vox_webhook_secret 未紧跟 vox_api_key');
});

$test('明文 vox_api_key 被转存为加密配置，并从插件配置清空', function () use ($setConfig, $readConfig, $check) {
    $setConfig([
        'vox_api_base_url' => 'https://api.example.invalid/partner/v1',
        'vox_api_key' => '  vxk_plain_from_config  ',
        'http_timeout' => 20,
    ]);
    $service = app(ProviderService::class);
    $check($service->syncVoxApiKeyFromConfig() === true, '应返回已迁移');

    $provider = ExtProvider::query()->where('code', 'vox')->first();
    $check($provider !== null, '未创建供应商');
    $check($provider->api_key === 'vxk_plain_from_config', '密钥未正确写入（或未按 encrypted cast 解密）');
    $check(str_starts_with($provider->base_url, 'https://api.example.invalid'), 'base_url 未取自插件配置');

    $config = $readConfig();
    $check($config['vox_api_key'] === '', '插件配置明文未清空');
    $check($config['http_timeout'] === 20, '其他配置项被破坏');
    $check($config['vox_api_base_url'] === 'https://api.example.invalid/partner/v1', 'base_url 配置被破坏');

    // 数据库中不应出现明文
    $raw = DB::table('ext_providers')->where('code', 'vox')->value('api_key');
    $check(!str_contains((string) $raw, 'vxk_plain_from_config'), '数据库中出现明文密钥');
});

$test('重复同步与留空配置不修改已存密钥', function () use ($setConfig, $check) {
    $setConfig(['vox_api_key' => '  ']);
    $service = app(ProviderService::class);
    $check($service->syncVoxApiKeyFromConfig() === false, '留空不应迁移');
    $before = ExtProvider::query()->where('code', 'vox')->first()->api_key;
    $check($service->syncVoxApiKeyFromConfig() === false, '重复同步应无操作');
    $after = ExtProvider::query()->where('code', 'vox')->first()->api_key;
    $check($before === $after, '密钥被意外修改');
});

$test('getStoredProvider 读取前自动触发转存', function () use ($setConfig, $readConfig, $check) {
    $setConfig(['vox_api_key' => 'vxk_via_get_provider']);
    app(ProviderService::class)->getStoredProvider('vox');
    $provider = ExtProvider::query()->where('code', 'vox')->first();
    $check($provider->api_key === 'vxk_via_get_provider', 'getStoredProvider 未触发转存');
    $check($readConfig()['vox_api_key'] === '', '明文未清空');
});

$test('未配置供应商时填入密钥可自动创建', function () use ($setConfig, $check) {
    ExtProvider::query()->delete();
    $setConfig(['vox_api_key' => 'vxk_new_provider']);
    app(ProviderService::class)->getVoxProvider();
    $provider = ExtProvider::query()->where('code', 'vox')->first();
    $check($provider !== null && $provider->api_key === 'vxk_new_provider', '未自动创建加密供应商');
});

$test('仅修改 base_url 时自动同步且不破坏已存密钥', function () use ($setConfig, $check) {
    $setConfig(['vox_api_key' => 'vxk_keep_key']);
    app(ProviderService::class)->getVoxProvider(); // 先把密钥存入
    $before = ExtProvider::query()->where('code', 'vox')->first();
    $check($before->api_key === 'vxk_keep_key', '前置密钥未存好');

    $setConfig(['vox_api_base_url' => 'https://new.example.invalid/v2']);
    $changed = app(ProviderService::class)->syncVoxConfigFromPlugin();
    $check($changed === true, 'base_url 变更应触发同步');
    $after = ExtProvider::query()->where('code', 'vox')->first();
    $check($after->base_url === 'https://new.example.invalid/v2', 'base_url 未同步');
    $check($after->api_key === 'vxk_keep_key', '密钥被意外修改');
});

$test('base_url 留空或相同不产生更新', function () use ($setConfig, $check) {
    $setConfig(['vox_api_base_url' => 'https://new.example.invalid/v2']);
    $service = app(ProviderService::class);
    $check($service->syncVoxConfigFromPlugin() === false, '相同 base_url 不应更新');

    $setConfig(['vox_api_base_url' => '   ']);
    $check($service->syncVoxConfigFromPlugin() === false, '空白 base_url 不应覆盖');
    $provider = ExtProvider::query()->where('code', 'vox')->first();
    $check($provider->base_url === 'https://new.example.invalid/v2', 'base_url 被空白覆盖');
});

$test('通过 getStoredProvider 读取前自动同步 base_url', function () use ($setConfig, $check) {
    $setConfig(['vox_api_base_url' => 'https://via-get.example.invalid/v3']);
    app(ProviderService::class)->getStoredProvider('vox');
    $provider = ExtProvider::query()->where('code', 'vox')->first();
    $check($provider->base_url === 'https://via-get.example.invalid/v3', 'getStoredProvider 未同步 base_url');
});

$test('明文 webhook_secret 被转存为加密配置并清空明文', function () use ($setConfig, $readConfig, $check) {
    $setConfig(['vox_webhook_secret' => '  whsec_secret_from_config  ']);
    $service = app(ProviderService::class);
    $check($service->syncVoxConfigFromPlugin() === true, 'webhook_secret 变更应触发同步');
    $provider = ExtProvider::query()->where('code', 'vox')->first();
    $check($provider->webhook_secret === 'whsec_secret_from_config', 'webhook_secret 未正确写入');
    $check($readConfig()['vox_webhook_secret'] === '', 'webhook_secret 明文未清空');
    $raw = DB::table('ext_providers')->where('code', 'vox')->value('webhook_secret');
    $check(!str_contains((string) $raw, 'whsec_secret_from_config'), '数据库中出现 webhook_secret 明文');
});

$test('仅改 webhook_secret 不破坏 api_key 与 base_url', function () use ($setConfig, $check) {
    $setConfig(['vox_api_key' => 'vxk_keep_valid_key', 'vox_api_base_url' => 'https://keep.example.invalid/v1']);
    app(ProviderService::class)->getVoxProvider();
    $before = ExtProvider::query()->where('code', 'vox')->first();
    $check($before->api_key === 'vxk_keep_valid_key' && $before->base_url === 'https://keep.example.invalid/v1');

    $setConfig(['vox_webhook_secret' => 'whsec_only_change']);
    app(ProviderService::class)->syncVoxConfigFromPlugin();
    $after = ExtProvider::query()->where('code', 'vox')->first();
    $check($after->webhook_secret === 'whsec_only_change', 'webhook_secret 未更新');
    $check($after->api_key === 'vxk_keep_valid_key', 'api_key 被破坏');
    $check($after->base_url === 'https://keep.example.invalid/v1', 'base_url 被破坏');
});

$test('webhook_secret 留空或相同不产生更新', function () use ($setConfig, $check) {
    $setConfig(['vox_webhook_secret' => 'whsec_stable']);
    app(ProviderService::class)->syncVoxConfigFromPlugin();
    $service = app(ProviderService::class);
    $check($service->syncVoxConfigFromPlugin() === false, '相同 webhook_secret 不应更新');
    $setConfig(['vox_webhook_secret' => '   ']);
    $check($service->syncVoxConfigFromPlugin() === false, '空白 webhook_secret 不应覆盖');
    $provider = ExtProvider::query()->where('code', 'vox')->first();
    $check($provider->webhook_secret === 'whsec_stable', 'webhook_secret 被空白覆盖');
});

$test('格式非法的 api_key 不覆盖已存凭证且明文保留提示', function () use ($setConfig, $readConfig, $check) {
    $setConfig(['vox_api_key' => 'vxk_valid_key_123456']);
    app(ProviderService::class)->syncVoxConfigFromPlugin();
    $before = ExtProvider::query()->where('code', 'vox')->first();
    $check($before->api_key === 'vxk_valid_key_123456', '前置合法 key 未存好');

    $setConfig(['vox_api_key' => '123']);
    $changed = app(ProviderService::class)->syncVoxConfigFromPlugin();
    $check($changed === false, '非法 key 不应触发同步');
    $after = ExtProvider::query()->where('code', 'vox')->first();
    $check($after->api_key === 'vxk_valid_key_123456', '非法 key 覆盖了真实凭证');
    $check($readConfig()['vox_api_key'] === '123', '非法 key 明文应保留以提示用户');
});

echo PHP_EOL . "Vox 连接信息配置同步回归：{$passed} 项通过，{$failed} 项失败" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
