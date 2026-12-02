<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Models\ExtPlanMapping;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Services\ProviderService;

/**
 * 套餐映射管理命令（管理员用，替代后台 UI 的最小入口）。
 *
 * 示例：
 *   provider-bridge:mapping 1 --locations=hk,jp-tokyo --protocols=vless,wireguard
 *   provider-bridge:mapping 1 --disable
 *   provider-bridge:mapping            （查看全部映射）
 */
class MappingCommand extends Command
{
    protected $signature = 'provider-bridge:mapping
        {plan_id? : Xboard 套餐 ID}
        {--locations= : 逗号分隔的 Vox 地区 ID，如 hk,jp-tokyo}
        {--protocols= : 逗号分隔的协议，如 vless,wireguard,amneziawg}
        {--node-group= : 自有节点组标识（可选）}
        {--devices=5 : 设备数上限}
        {--disable : 禁用该映射}
        {--enable : 启用该映射}';

    protected $description = '管理 Xboard 套餐与 Vox 资源的映射（指定的地区将自动标记为可售）';

    public function handle(ProviderService $providerService): int
    {
        $planId = $this->argument('plan_id');

        if (!$planId) {
            return $this->listMappings();
        }

        try {
            $provider = $providerService->getVoxProvider();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }

        $mapping = ExtPlanMapping::query()->where('plan_id', (int) $planId)->first();

        if ($this->option('disable')) {
            if (!$mapping) {
                $this->error("套餐 {$planId} 无映射");
                return 1;
            }
            $mapping->forceFill(['enabled' => false])->save();
            $this->info("套餐 {$planId} 映射已禁用");
            return 0;
        }

        $locations = $this->parseList($this->option('locations'));
        $protocols = $this->parseList($this->option('protocols'));

        if ($this->option('enable')) {
            if (!$mapping) {
                $this->error("套餐 {$planId} 无映射");
                return 1;
            }
            $mapping->forceFill(['enabled' => true])->save();
            $this->info("套餐 {$planId} 映射已启用");
            return 0;
        }

        if (empty($locations) || empty($protocols)) {
            $this->error('创建/更新映射需要 --locations 与 --protocols');
            return 1;
        }

        $validProtocols = ['vless', 'wireguard', 'amneziawg'];
        $invalid = array_diff($protocols, $validProtocols);
        if ($invalid) {
            $this->error('无效协议: ' . implode(', ', $invalid) . '（可选: ' . implode(', ', $validProtocols) . '）');
            return 1;
        }

        // 校验地区存在 + 标记可售
        $locationRows = ExtProviderLocation::query()
            ->where('provider_id', $provider->id)
            ->whereIn('location_id', $locations)
            ->get()
            ->keyBy('location_id');

        $missing = array_diff($locations, $locationRows->keys()->all());
        if ($missing) {
            $this->error('以下地区不存在（先运行 provider-bridge:sync-locations）: ' . implode(', ', $missing));
            return 1;
        }

        ExtProviderLocation::query()
            ->where('provider_id', $provider->id)
            ->whereIn('location_id', $locations)
            ->update(['sellable' => true]);

        ExtPlanMapping::query()->updateOrCreate(
            ['plan_id' => (int) $planId, 'provider_id' => $provider->id],
            [
                'locations' => array_values($locations),
                'protocols' => array_values($protocols),
                'node_group' => $this->option('node-group'),
                'max_devices' => max(1, min(5, (int) $this->option('devices'))),
                'enabled' => true,
            ]
        );

        $this->info("套餐 {$planId} 映射已保存：");
        $this->line('  地区: ' . implode(', ', $locations));
        $this->line('  协议: ' . implode(', ', $protocols));
        $this->line('  设备上限: ' . $this->option('devices'));

        return 0;
    }

    private function listMappings(): int
    {
        $rows = ExtPlanMapping::query()
            ->orderBy('plan_id')
            ->get()
            ->map(fn (ExtPlanMapping $m) => [
                $m->plan_id,
                implode(', ', $m->locations ?? []),
                implode(', ', $m->protocols ?? []),
                $m->max_devices,
                $m->enabled ? 'yes' : 'no',
            ])
            ->all();

        $this->table(['plan_id', 'locations', 'protocols', 'devices', 'enabled'], $rows);

        return 0;
    }

    private function parseList(?string $value): array
    {
        if (!$value) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }
}
