<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Services\LocationManager;
use Plugin\ProviderBridge\Services\ProviderService;

class SyncLocationsCommand extends Command
{
    protected $signature = 'provider-bridge:sync-locations';

    protected $description = '从 Vox 同步地区列表到 ext_provider_locations';

    public function handle(ProviderService $service): int
    {
        try {
            $provider = $service->getVoxProvider();
            $client = $service->getVoxClient();
            $result = (new LocationManager($client, $provider))->sync();
        } catch (VoxApiException $e) {
            $this->error('Vox API 错误: ' . $e->getMessage());
            return 1;
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }

        $this->info("同步完成：{$result['synced']} 个地区");

        $rows = array_map(
            fn ($dto) => [$dto->id, $dto->label, $dto->country, implode(', ', $dto->protocols)],
            $result['locations']
        );
        $this->table(['location_id', 'label', 'country', 'protocols'], $rows);

        $this->line('提示：地区默认不可售（sellable=false），可在后台或后续管理接口中按套餐开通。');

        return 0;
    }
}
