<?php

namespace Plugin\ProviderBridge\Providers\Vox\DTO;

/**
 * 归一化后的上游地区对象。
 */
final class LocationDTO
{
    /**
     * @param list<string> $protocols 该地区支持的协议，如 vless / wireguard / amneziawg
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $country,
        public readonly ?string $countryName,
        public readonly ?string $city,
        public readonly ?string $continent,
        public readonly array $protocols,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            label: (string) ($data['label'] ?? ''),
            country: (string) ($data['country'] ?? ''),
            countryName: isset($data['country_name']) ? (string) $data['country_name'] : null,
            city: isset($data['city']) ? (string) $data['city'] : null,
            continent: isset($data['continent']) ? (string) $data['continent'] : null,
            protocols: array_values(array_map('strval', (array) ($data['protocols'] ?? []))),
        );
    }
}
