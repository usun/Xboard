<?php

namespace Plugin\ProviderBridge\Controllers\Admin;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Services\LocationManager;
use Plugin\ProviderBridge\Services\ProviderService;

class PlanMappingController extends PluginController
{
    private const VALID_PROTOCOLS = ['vless', 'wireguard', 'amneziawg'];

    public function index(Request $request)
    {
        return $this->success(
            ExtPlanMapping::query()
                ->orderBy('plan_id')
                ->get()
                ->map(fn ($m) => [
                    'id' => $m->id,
                    'plan_id' => $m->plan_id,
                    'node_group' => $m->node_group,
                    'locations' => $m->locations,
                    'protocols' => $m->protocols,
                    'max_devices' => $m->max_devices,
                    'enabled' => $m->enabled,
                ])
        );
    }

    public function store(Request $request)
    {
        $data = $this->validateMapping($request);

        $mapping = ExtPlanMapping::query()->updateOrCreate(
            ['plan_id' => $data['plan_id'], 'provider_id' => $this->voxProviderId()],
            collect($data)->except('plan_id')->all()
        );

        $this->markSellable($data['locations']);

        return $this->success(['id' => $mapping->id]);
    }

    public function update(Request $request, int $id)
    {
        $mapping = ExtPlanMapping::query()->find($id);
        if (!$mapping) {
            return $this->fail([404, '映射不存在']);
        }

        $data = $this->validateMapping($request);
        $mapping->forceFill(collect($data)->except('plan_id')->all())->save();
        $this->markSellable($data['locations']);

        return $this->success();
    }

    public function destroy(Request $request, int $id)
    {
        ExtPlanMapping::query()->where('id', $id)->delete();

        return $this->success();
    }

    /**
     * 已同步地区列表（含可售状态）。
     */
    public function locations(Request $request)
    {
        return $this->success(
            ExtProviderLocation::query()
                ->orderBy('id')
                ->get()
                ->map(fn ($l) => [
                    'id' => $l->id,
                    'location_id' => $l->location_id,
                    'label' => $l->label,
                    'country' => $l->country,
                    'continent' => $l->continent,
                    'protocols' => $l->protocols,
                    'sellable' => $l->sellable,
                    'last_synced_at' => $l->last_synced_at,
                ])
        );
    }

    public function updateLocation(Request $request, int $id)
    {
        $data = $request->validate([
            'sellable' => ['required', 'boolean'],
        ]);

        $location = ExtProviderLocation::query()->find($id);
        if (!$location) {
            return $this->fail([404, '地区不存在']);
        }

        $location->forceFill(['sellable' => $data['sellable']])->save();

        return $this->success();
    }

    /**
     * 触发地区同步。
     */
    public function syncLocations(Request $request, ProviderService $providerService)
    {
        try {
            $provider = $providerService->getVoxProvider();
            $client = $providerService->getVoxClient();
            $result = (new LocationManager($client, $provider))->sync();
        } catch (\Throwable $e) {
            return $this->fail([500, '同步失败: ' . mb_substr($e->getMessage(), 0, 120)]);
        }

        return $this->success(['synced' => $result['synced']]);
    }

    private function voxProviderId(): int
    {
        return app(ProviderService::class)->getVoxProvider()->id;
    }

    private function markSellable(array $locations): void
    {
        ExtProviderLocation::query()
            ->whereIn('location_id', $locations)
            ->update(['sellable' => true]);
    }

    private function validateMapping(Request $request): array
    {
        return $request->validate([
            'plan_id' => ['required', 'integer', 'min:1'],
            'locations' => ['required', 'array', 'min:1'],
            'locations.*' => ['required', 'string', 'max:64'],
            'protocols' => ['required', 'array', 'min:1'],
            'protocols.*' => ['required', Rule::in(self::VALID_PROTOCOLS)],
            'node_group' => ['nullable', 'string', 'max:64'],
            'max_devices' => ['nullable', 'integer', 'min:1', 'max:5'],
            'enabled' => ['nullable', 'boolean'],
        ]) + ['max_devices' => 5, 'enabled' => true];
    }
}
