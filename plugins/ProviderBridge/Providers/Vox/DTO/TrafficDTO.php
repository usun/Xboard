<?php

namespace Plugin\ProviderBridge\Providers\Vox\DTO;

/**
 * 归一化后的 Vox 流量明细。
 *
 * 内部统一使用 bytes；Vox 的 GB 为 10^9 字节，与 Xboard 的 GiB 不同。
 */
final class TrafficDTO
{
    /**
     * @param list<array{date: string, up_bytes: int, down_bytes: int, total_bytes: int, locations: array}> $daily
     * @param array{up_bytes: int, down_bytes: int, total_bytes: int, total_gb: float|null} $month
     */
    public function __construct(
        public readonly string $externalId,
        public readonly int $days,
        public readonly array $daily,
        public readonly array $month,
    ) {
    }

    public static function fromArray(array $data, string $fallbackExternalId = ''): self
    {
        $daily = [];

        foreach ((array) ($data['daily'] ?? []) as $item) {
            if (!is_array($item) || empty($item['date'])) {
                continue;
            }

            $daily[] = [
                'date' => (string) $item['date'],
                'up_bytes' => (int) ($item['up_bytes'] ?? 0),
                'down_bytes' => (int) ($item['down_bytes'] ?? 0),
                'total_bytes' => (int) ($item['total_bytes'] ?? 0),
                'locations' => (array) ($item['locations'] ?? []),
            ];
        }

        $month = (array) ($data['month'] ?? []);

        return new self(
            externalId: (string) ($data['external_id'] ?? $fallbackExternalId),
            days: (int) ($data['days'] ?? count($daily)),
            daily: $daily,
            month: [
                'up_bytes' => (int) ($month['up_bytes'] ?? 0),
                'down_bytes' => (int) ($month['down_bytes'] ?? 0),
                'total_bytes' => (int) ($month['total_bytes'] ?? 0),
                'total_gb' => isset($month['total_gb']) ? (float) $month['total_gb'] : null,
            ],
        );
    }

    /**
     * 汇总某个时间区间（UTC 日期闭开区间）内的 Vox 用量。
     *
     * @return int|null 明细未覆盖完整账期时返回 null（调用方需降级处理）
     */
    public function sumBetween(string $startDateUtc, ?string $endDateUtc = null): ?int
    {
        if ($this->daily === []) {
            return null;
        }

        $dates = array_column($this->daily, 'date');
        sort($dates);

        $earliest = $dates[0];

        // 账期起点早于上游返回的最早日期 → 无法确认区间内完整用量
        if ($startDateUtc < $earliest) {
            return null;
        }

        $sum = 0;
        foreach ($this->daily as $row) {
            if ($row['date'] < $startDateUtc) {
                continue;
            }
            if ($endDateUtc !== null && $row['date'] >= $endDateUtc) {
                continue;
            }
            $sum += $row['total_bytes'];
        }

        // 账期终点晚于上游最新日期（正常情况：最新为今天）不作为缺失判断，
        // 因为 Vox 计量本身有约 1 分钟延迟，且用户账期不会早于今天结束。
        return $sum;
    }
}
