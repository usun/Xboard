<?php

namespace Plugin\ProviderBridge\Protocols;

/** 格式 flag 与版本信息分开处理，保留客户端原有的节点版本过滤。 */
final class ClientInfo
{
    public static function restore(array $flags, ?string $name, ?string $version, ?string $agent): array
    {
        $aliases = ['mihomo' => 'meta', 'clash-meta' => 'meta', 'clashmeta' => 'meta',
            'clashverge' => 'verge', 'clash-verge' => 'verge', 'clash-verge-rev' => 'verge',
            'surge-ios' => 'surge', 'surge-mac' => 'surge', 'surge ios' => 'surge', 'surge mac' => 'surge'];
        $aliases = array_filter($aliases, static fn ($canonical) => in_array($canonical, $flags, true));
        $names = array_values(array_unique([...$flags, ...array_keys($aliases)]));
        usort($names, static fn ($a, $b) => strlen($b) <=> strlen($a));
        $pattern = '/\b(' . implode('|', array_map(static fn ($value) => preg_quote($value, '/'), $names))
            . ')[\s\/]v?(\d+(?:\.\d+){0,2})/i';
        foreach ([$agent, request()->header('User-Agent')] as $candidate) {
            if (preg_match($pattern, $candidate ?? '', $matches)) {
                $name = strtolower($matches[1]);
                $name = $aliases[$name] ?? $name;
                $version = $matches[2];
                break;
            }
        }
        // 没有版本时仍执行全局白名单，不让客户端专有规则比较 null。
        return [empty($version) ? null : ($aliases[$name ?? ''] ?? $name), $version];
    }
}
