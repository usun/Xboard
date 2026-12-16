<?php

// 仅使用内存数据库，验证保存映射不会改写套餐权限组。
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Plugin\ProviderBridge\Controllers\Admin\MappingPageController;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Services\ProviderService;

config(['database.default' => 'mapping_test', 'database.connections.mapping_test' => [
    'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
]]);
Schema::create('v2_plan', function (Blueprint $table) {
    $table->id(); $table->integer('group_id')->nullable();
});
Schema::create('v2_server_group', function (Blueprint $table) {
    $table->id(); $table->string('name');
});
foreach ([
    '2026_12_01_000001_create_ext_providers_table.php' => 'CreateExtProvidersTable',
    '2026_12_01_000003_create_ext_plan_mappings_table.php' => 'CreateExtPlanMappingsTable',
    '2026_12_01_000004_create_ext_provider_locations_table.php' => 'CreateExtProviderLocationsTable',
] as $file => $class) {
    require dirname(__DIR__) . '/database/migrations/' . $file;
    (new $class())->up();
}
DB::table('v2_server_group')->insert(['id' => 2, 'name' => '套餐原权限组']);
DB::table('v2_plan')->insert([['id' => 7, 'group_id' => 2], ['id' => 8, 'group_id' => null]]);
$app->instance(ProviderService::class, new class extends ProviderService {
    public function getVoxProvider(): ExtProvider { return (new ExtProvider())->forceFill(['id' => 1]); }
});
$controller = new MappingPageController();
require dirname(__DIR__) . '/database/migrations/2026_12_06_000011_drop_node_group_from_ext_plan_mappings_table.php';
$migration = new DropNodeGroupFromExtPlanMappingsTable();
// 覆盖已有数据升级，并验证回滚只恢复结构、重复执行不出错。
DB::table('ext_plan_mappings')->insert([
    'provider_id' => 1, 'plan_id' => 7, 'node_group' => '过时组名',
    'locations' => '["hk"]', 'protocols' => '["vless"]', 'max_devices' => 2, 'enabled' => true,
]);
$migration->up();
$migration->up();
$migration->down();
$migration->down();
$migration->up();
if (Schema::hasColumn('ext_plan_mappings', 'node_group') || DB::table('ext_plan_mappings')->count() !== 1) {
    throw new RuntimeException('迁移未删除冗余列或影响了已有映射');
}
foreach ([[], ['group_id' => 99, 'node_group' => '伪造组'], ['group_id' => null]] as $extra) {
    foreach ([7 => 2, 8 => null] as $planId => $groupId) {
        $controller->save(Request::create('/', 'POST', $extra + [
            'plan_id' => $planId, 'locations' => ['hk'], 'protocols' => ['vless'], 'max_devices' => 2,
        ]));
        if (DB::table('v2_plan')->where('id', $planId)->value('group_id') !== $groupId) {
            throw new RuntimeException('保存映射改写了套餐权限组');
        }
        if (DB::table('ext_plan_mappings')->where('plan_id', $planId)->value('max_devices') !== 2) {
            throw new RuntimeException('删除冗余列后映射保存失败');
        }
    }
}
$legacy = new \Plugin\ProviderBridge\Controllers\Admin\PlanMappingController();
$payload = ['plan_id' => 7, 'locations' => ['hk'], 'protocols' => ['vless'], 'node_group' => '旧客户端值'];
$legacy->store(Request::create('/', 'POST', $payload));
$id = DB::table('ext_plan_mappings')->where('plan_id', 7)->value('id');
$legacy->update(Request::create('/', 'POST', $payload), $id);
$response = $legacy->index(Request::create('/'))->getData(true);
if (str_contains(json_encode($response), 'node_group')) {
    throw new RuntimeException('旧接口仍返回已删除字段');
}
echo '通过：冗余列升级及回滚、六种保存场景和旧映射接口均通过，套餐权限组保持不变。' . PHP_EOL;
