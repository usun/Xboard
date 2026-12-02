<?php

namespace Plugin\ProviderBridge\Services;

use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtProviderLocation;
use Plugin\ProviderBridge\Providers\Vox\DTO\LocationDTO;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

class LocationManager
{
    public function __construct(
        private readonly VoxClient $client,
        private readonly ExtProvider $provider,
    ) {
    }

    /**
     * 从上游同步地区到 ext_provider_locations。
     *
     * - 按 (provider_id, location_id) upsert，幂等可重复执行
     * - 不覆盖 sellable（管理员可售开关）
     *
     * @return array{synced: int, locations: LocationDTO[]}
     */
    public function sync(): array
    {
        $dtos = $this->client->getLocations();
        $now = now();

        foreach ($dtos as $dto) {
            ExtProviderLocation::query()->updateOrCreate(
                [
                    'provider_id' => $this->provider->id,
                    'location_id' => $dto->id,
                ],
                [
                    'label' => $dto->label,
                    'country' => $dto->country,
                    'country_name' => $dto->countryName,
                    'city' => $dto->city,
                    'continent' => $dto->continent,
                    'protocols' => $dto->protocols,
                    'last_synced_at' => $now,
                ]
            );
        }

        return [
            'synced' => count($dtos),
            'locations' => $dtos,
        ];
    }
}
