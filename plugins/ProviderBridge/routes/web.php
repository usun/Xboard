<?php

use Illuminate\Support\Facades\Route;
use Plugin\ProviderBridge\Controllers\Admin\MappingPageController;
use Plugin\ProviderBridge\Controllers\Admin\MonitoringController;
use Plugin\ProviderBridge\Controllers\Admin\TrafficPageController;

/*
 * 一站式套餐资源映射独立管理页（同源，复用管理端 access_token）。
 * 访问地址：/admin/plugin/provider-bridge/mapping
 */
Route::get('admin/plugin/provider-bridge/mapping', [MappingPageController::class, 'show']);

/*
 * 运营监控独立管理页（上游余额 / 共享流量账本 / Webhook 事件日志）。
 * 访问地址：/admin/plugin/provider-bridge/monitoring
 */
Route::get('admin/plugin/provider-bridge/monitoring', [MonitoringController::class, 'show']);

// 流量监控独立页；只提供页面外壳，列表和明细接口均验证管理员权限。
Route::get('admin/plugin/provider-bridge/traffic', [TrafficPageController::class, 'show']);
