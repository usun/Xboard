<?php

namespace Plugin\ProviderBridge\Controllers\Admin;

use App\Http\Controllers\PluginController;
use App\Models\Plan;
use App\Models\ServerGroup;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Services\LocationManager;
use Plugin\ProviderBridge\Services\ProviderService;

/**
 * 一站式“套餐资源映射”独立管理页（方案 B）。
 *
 * - show(): 渲染 Blade 页面（独立于 admin SPA，同源共享管理端 access_token）
 * - bootstrap(): 页面初始化数据（套餐 / 自建节点组 / Vox 地区 / 已有映射）
 * - save(): 保存某套餐的 Vox 地区 / 协议 / 设备上限
 * - syncLocations(): 页面内触发 Vox 地区同步
 *
 * 说明：Xboard 原生“自建节点”由套餐的 group_id 决定，本页只展示、不改动；
 * node_group 字段仅作记录用途。
 */
class MappingPageController extends PluginController
{
    public function show()
    {
        $securePath = trim((string) admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))
        ), '/');

        return view('ProviderBridge::mapping', [
            'apiBase' => '/api/v2/' . $securePath . '/plugin/provider-bridge',
            'loginUrl' => '/api/v2/passport/auth/login',
        ]);
    }

    public function bootstrap()
    {
        $plans = Plan::query()
            ->orderBy('id')
            ->get(['id', 'name', 'group_id'])
            ->map(fn (Plan $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'group_id' => $p->group_id,
            ]);

        $groups = ServerGroup::query()
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (ServerGroup $g) => ['id' => $g->id, 'name' => $g->name])
            ->values();

        $locations = ExtProviderLocation::query()
            ->orderBy('id')
            ->get()
            ->map(fn (ExtProviderLocation $l) => [
                'location_id' => $l->location_id,
                'label' => $l->label,
                'country' => $l->country,
                'protocols' => (array) $l->protocols,
                'sellable' => (bool) $l->sellable,
            ])
            ->values();

        $mappings = ExtPlanMapping::query()
            ->get()
            ->keyBy('plan_id')
            ->map(fn (ExtPlanMapping $m) => [
                'node_group' => $m->node_group,
                'locations' => (array) $m->locations,
                'protocols' => (array) $m->protocols,
                'max_devices' => (int) $m->max_devices,
                'enabled' => (bool) $m->enabled,
            ]);

        return $this->success([
            'plans' => $plans->values(),
            'groups' => $groups,
            'locations' => $locations,
            'mappings' => $mappings,
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'min:1'],
            'group_id' => ['nullable', 'integer', 'min:1'],
            'node_group' => ['nullable', 'string', 'max:64'],
            'locations' => ['required', 'array', 'min:1'],
            'locations.*' => ['string'],
            'protocols' => ['required', 'array', 'min:1'],
            'protocols.*' => ['in:vless,wireguard,amneziawg'],
            'max_devices' => ['nullable', 'integer', 'min:1', 'max:5'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $providerId = app(ProviderService::class)->getVoxProvider()->id;

        $plan = Plan::query()->find((int) $data['plan_id']);
        if (!$plan) {
            return $this->fail([422, '套餐不存在']);
        }

        $group = null;
        if (!empty($data['group_id'])) {
            $group = ServerGroup::query()->find((int) $data['group_id']);
            if (!$group) {
                return $this->fail([422, '自建节点组不存在']);
            }
        }

        // 生效：把所选节点组写入套餐权限组，下单时复制到 user.group_id，决定自有节点
        $plan->forceFill(['group_id' => $group ? $group->id : null])->save();

        $payload = [
            'provider_id' => $providerId,
            'plan_id' => (int) $data['plan_id'],
            'node_group' => $group ? $group->name : ($data['node_group'] ?? null),
            'locations' => array_values(array_unique($data['locations'])),
            'protocols' => array_values(array_unique($data['protocols'])),
            'max_devices' => (int) ($data['max_devices'] ?? 5),
            'enabled' => (bool) ($data['enabled'] ?? true),
        ];

        $mapping = ExtPlanMapping::query()->updateOrCreate(
            ['plan_id' => $payload['plan_id'], 'provider_id' => $providerId],
            $payload
        );

        ExtProviderLocation::query()
            ->whereIn('location_id', $payload['locations'])
            ->update(['sellable' => true]);

        return $this->success([
            'id' => $mapping->id,
            'group_id' => $plan->group_id,
        ]);
    }

    public function syncLocations()
    {
        $providerService = app(ProviderService::class);

        (new LocationManager($providerService->getVoxClient(), $providerService->getVoxProvider()))->sync();

        return $this->success(true);
    }
}
