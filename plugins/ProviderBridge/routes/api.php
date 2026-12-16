<?php

use Illuminate\Support\Facades\Route;
use Plugin\ProviderBridge\Controllers\CapabilitiesController;
use Plugin\ProviderBridge\Controllers\Admin\MappingPageController;
use Plugin\ProviderBridge\Controllers\Admin\MonitoringController;
use Plugin\ProviderBridge\Controllers\Admin\MonitoringCrudController;
use Plugin\ProviderBridge\Controllers\Admin\TrafficPageController;
use Plugin\ProviderBridge\Controllers\Admin\PingController as AdminPingController;
use Plugin\ProviderBridge\Controllers\Admin\PlanMappingController;
use Plugin\ProviderBridge\Controllers\User\ConfigController;
use Plugin\ProviderBridge\Controllers\User\DeviceController;
use Plugin\ProviderBridge\Controllers\User\NodeController;
use Plugin\ProviderBridge\Controllers\User\TrafficController;
use Plugin\ProviderBridge\Controllers\User\PingController as UserPingController;
use Plugin\ProviderBridge\Controllers\Webhook\VoxController as VoxWebhookController;

Route::group(['prefix' => 'api/v1/provider-bridge'], function () {
    // 用户端能力发现：插件停用后路由不存在，前端据此回退原生接口
    Route::get('capabilities', [CapabilitiesController::class, 'index']);

    // Vox Webhook：公网接口，仅依赖 HMAC 验签，不使用登录态
    Route::post('webhook/vox', [VoxWebhookController::class, 'handle']);

    // 用户侧接口：需 Xboard 登录态（Sanctum）
    Route::middleware('user')->group(function () {
        Route::get('ping', [UserPingController::class, 'ping']);
        Route::get('nodes', [NodeController::class, 'index']);
        Route::get('traffic', [TrafficController::class, 'index']);
        Route::get('traffic/summary', [TrafficController::class, 'summary']);
        Route::get('config/locations', [ConfigController::class, 'locations']);
        Route::get('config/wireguard', [ConfigController::class, 'wireguard']);
        Route::get('config/amneziawg', [ConfigController::class, 'amneziawg']);
        Route::get('devices', [DeviceController::class, 'index']);
        Route::delete('devices/{device}', [DeviceController::class, 'destroy'])->whereNumber('device');
    });

    // 管理侧接口：需管理员权限
    Route::middleware('admin')->group(function () {
        Route::get('admin/ping', [AdminPingController::class, 'ping']);

        // 套餐资源映射
        Route::get('admin/plan-mappings', [PlanMappingController::class, 'index']);
        Route::post('admin/plan-mappings', [PlanMappingController::class, 'store']);
        Route::put('admin/plan-mappings/{id}', [PlanMappingController::class, 'update'])->whereNumber('id');
        Route::delete('admin/plan-mappings/{id}', [PlanMappingController::class, 'destroy'])->whereNumber('id');

        // 地区管理
        Route::get('admin/locations', [PlanMappingController::class, 'locations']);
        Route::put('admin/locations/{id}', [PlanMappingController::class, 'updateLocation'])->whereNumber('id');
        Route::post('admin/locations/sync', [PlanMappingController::class, 'syncLocations']);

        // 运营监控：余额、共享流量账本、Webhook 日志
        Route::get('admin/billing', [MonitoringController::class, 'billing']);
        Route::get('admin/traffic', [MonitoringController::class, 'traffic']);
        Route::get('admin/webhooks', [MonitoringController::class, 'webhooks']);

        // 运维操作：手动权益对账与 Webhook 重试
        Route::post('admin/reconcile-entitlements', [MonitoringController::class, 'reconcile']);
        Route::post('admin/webhooks/retry', [MonitoringController::class, 'retryWebhooks']);
    });
});

/*
 * Xboard 管理端插件 CRUD（config.json 的 admin_crud）走 /api/v2/{secure_path}/plugin/{code}/...
 * 该路径与核心 AdminRoute 保持一致：前缀 api/v2 + secure_path + admin 中间件。
 */
$adminSecurePath = trim((string) admin_setting(
    'secure_path',
    admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))
), '/');

Route::group([
    'prefix' => 'api/v2/' . $adminSecurePath,
    'middleware' => ['admin'],
], function () {
    // 运营监控只读表格（admin_menus 侧边栏菜单）
    Route::get('plugin/provider-bridge/traffic/list', [MonitoringCrudController::class, 'trafficList']);
    Route::get('plugin/provider-bridge/traffic/users/{id}', [TrafficPageController::class, 'detail'])->whereNumber('id');
    Route::get('plugin/provider-bridge/webhooks/list', [MonitoringCrudController::class, 'webhooksList']);

    // 一站式独立页（套餐下拉 + Vox 地区多选）
    Route::get('plugin/provider-bridge/mapping/bootstrap', [MappingPageController::class, 'bootstrap']);
    Route::post('plugin/provider-bridge/mapping/save', [MappingPageController::class, 'save']);
    Route::post('plugin/provider-bridge/mapping/sync-locations', [MappingPageController::class, 'syncLocations']);
});
