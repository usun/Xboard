<?php

namespace Plugin\ProviderBridge\Controllers\Admin;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Services\ProviderService;

/**
 * 供 Xboard 管理端插件 CRUD（config.json 的 admin_crud）调用的套餐映射接口。
 *
 * 契约与 admin SPA 的 pluginCrud 组件保持一致：
 * - list   返回 {data: [...], total: n}，分页参数 current/pageSize/search/sort_field/sort_order
 * - save   接收整行记录（含 id 表示编辑），创建/更新后返回任意 JSON
 * - delete 接收 {id}
 *
 * 说明：管理端通用 CRUD 仅支持标量字段，locations / protocols 用逗号分隔文本承载。
 */
class PlanMappingCrudController extends PluginController
{
    private const VALID_PROTOCOLS = ['vless', 'wireguard', 'amneziawg'];

    public function list(Request $request)
    {
        $current = max(1, (int) $request->input('current', 1));
        $pageSize = max(1, min(200, (int) $request->input('pageSize', 20)));

        $query = ExtPlanMapping::query();

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('plan_id', 'like', '%' . $search . '%')
                    ->orWhere('node_group', 'like', '%' . $search . '%');
            });
        }

        $sortField = (string) $request->input('sort_field', 'id');
        $sortOrder = $request->input('sort_order', 'desc') === 'asc' ? 'asc' : 'desc';

        if (in_array($sortField, ['id', 'plan_id', 'max_devices'], true)) {
            $query->orderBy($sortField, $sortOrder);
        } else {
            $query->orderBy('id', 'desc');
        }

        $total = $query->count();

        $rows = $query
            ->forPage($current, $pageSize)
            ->get()
            ->map(fn (ExtPlanMapping $m) => [
                'id' => $m->id,
                'plan_id' => $m->plan_id,
                'node_group' => $m->node_group ?? '',
                'locations' => implode(',', (array) ($m->locations ?? [])),
                'protocols' => implode(',', (array) ($m->protocols ?? [])),
                'max_devices' => (int) $m->max_devices,
                'enabled' => (bool) $m->enabled,
            ])
            ->all();

        return response()->json(['data' => $rows, 'total' => $total]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'plan_id' => ['required', 'integer', 'min:1'],
            'node_group' => ['nullable', 'string', 'max:64'],
            'locations' => ['required', 'string'],
            'protocols' => ['required', 'string'],
            'max_devices' => ['nullable', 'integer', 'min:1', 'max:5'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $locations = $this->parseList((string) $data['locations']);
        $protocols = $this->parseList((string) $data['protocols']);

        if ($locations === [] || $protocols === []) {
            return response()->json(['message' => 'locations / protocols 不能为空'], 422);
        }

        $invalid = array_diff($protocols, self::VALID_PROTOCOLS);

        if ($invalid !== []) {
            return response()->json(['message' => '无效协议: ' . implode(',', $invalid)], 422);
        }

        $providerId = app(ProviderService::class)->getVoxProvider()->id;

        $payload = [
            'provider_id' => $providerId,
            'plan_id' => (int) $data['plan_id'],
            'node_group' => $data['node_group'] ?? null,
            'locations' => $locations,
            'protocols' => $protocols,
            'max_devices' => (int) ($data['max_devices'] ?? 5),
            'enabled' => (bool) ($data['enabled'] ?? true),
        ];

        $mapping = !empty($data['id'])
            ? ExtPlanMapping::query()->find((int) $data['id'])
            : null;

        if ($mapping) {
            $mapping->forceFill($payload)->save();
        } else {
            $mapping = ExtPlanMapping::query()->updateOrCreate(
                ['plan_id' => $payload['plan_id'], 'provider_id' => $providerId],
                $payload
            );
        }

        $this->markSellable($locations);

        return response()->json(['data' => ['id' => $mapping->id]]);
    }

    public function delete(Request $request)
    {
        $id = (int) $request->input('id');

        if ($id > 0) {
            ExtPlanMapping::query()->where('id', $id)->delete();
        }

        return response()->json(['data' => null]);
    }

    /**
     * @return list<string>
     */
    private function parseList(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    /**
     * @param list<string> $locations
     */
    private function markSellable(array $locations): void
    {
        if ($locations === []) {
            return;
        }

        ExtProviderLocation::query()
            ->whereIn('location_id', $locations)
            ->update(['sellable' => true]);
    }
}
