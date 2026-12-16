<?php

namespace Plugin\ProviderBridge\Protocols;

/** 将发行版旧模板中已知的废弃字段迁移到对应内核格式，不改数据库模板。 */
final class SingBoxConfig
{
    public static function adapt(array $config, ?string $version): array
    {
        // 无内核版本时交付 1.12+ 格式；旧内核需提供真实版本 UA 才能降级。
        $version ??= '1.12.0';
        if (version_compare($version, '1.11.0', '<')) {
            return $config; // 更早版本仍由上游处理器执行已有降级逻辑。
        }

        $prefixRules = [];
        foreach ($config['inbounds'] ?? [] as $index => $inbound) {
            if (!empty($inbound['sniff']) || !empty($inbound['domain_strategy'])) {
                $tag = $inbound['tag'] ?? 'provider-bridge-in-' . $index;
                $inbound['tag'] = $tag;
                if (!empty($inbound['sniff'])) {
                    $rule = ['inbound' => [$tag], 'action' => 'sniff'];
                    if (isset($inbound['sniff_timeout'])) {
                        $rule['timeout'] = $inbound['sniff_timeout'];
                    }
                    $prefixRules[] = $rule;
                }
                if (!empty($inbound['domain_strategy']) && $inbound['domain_strategy'] !== 'as_is') {
                    $prefixRules[] = ['inbound' => [$tag], 'action' => 'resolve', 'strategy' => $inbound['domain_strategy']];
                }
            }
            unset($inbound['sniff'], $inbound['sniff_timeout'], $inbound['sniff_override_destination'],
                $inbound['domain_strategy'], $inbound['endpoint_independent_nat']);
            $config['inbounds'][$index] = $inbound;
        }

        $special = [];
        foreach ($config['outbounds'] ?? [] as $index => $outbound) {
            if (in_array($outbound['type'] ?? '', ['block', 'dns'], true)) {
                $special[$outbound['tag']] = $outbound['type'];
                unset($config['outbounds'][$index]);
            }
        }
        $config['outbounds'] = array_values($config['outbounds'] ?? []);
        $convertRules = static function (array $rules) use (&$convertRules, $special): array {
            foreach ($rules as &$rule) {
                if (isset($rule['rules'])) {
                    $rule['rules'] = $convertRules($rule['rules']);
                }
                if (isset($special[$rule['outbound'] ?? ''])) {
                    $rule['action'] = $special[$rule['outbound']] === 'dns' ? 'hijack-dns' : 'reject';
                    unset($rule['outbound']);
                }
            }
            return $rules;
        };
        $config['route']['rules'] = [...$prefixRules, ...$convertRules($config['route']['rules'] ?? [])];

        if (version_compare($version, '1.12.0', '>=')) {
            $config = self::modernizeDns($config);
        }
        return $config;
    }

    private static function modernizeDns(array $config): array
    {
        $rcodeServers = [];
        $rcodes = ['success' => 'NOERROR', 'format_error' => 'FORMERR', 'server_failure' => 'SERVFAIL',
            'name_error' => 'NXDOMAIN', 'not_implemented' => 'NOTIMP', 'refused' => 'REFUSED'];
        foreach ($config['dns']['servers'] ?? [] as $index => $server) {
            if (isset($server['type']) || !isset($server['address'])) {
                continue;
            }
            $address = $server['address'];
            if (str_starts_with($address, 'rcode://')) {
                $rcodeServers[$server['tag']] = $rcodes[substr($address, 8)] ?? 'REFUSED';
                unset($config['dns']['servers'][$index]);
                continue;
            }
            if ($address === 'local') {
                $server['type'] = 'local';
            } else {
                $parts = parse_url(str_contains($address, '://') ? $address : 'udp://' . $address);
                if (!$parts || !isset($parts['host']) || !in_array($parts['scheme'], ['udp', 'tcp', 'tls', 'https', 'quic', 'h3'], true)) {
                    continue; // 不猜测自定义模板中未知传输的语义。
                }
                $server['type'] = $parts['scheme'];
                $server['server'] = trim($parts['host'], '[]');
                if (isset($parts['port'])) {
                    $server['server_port'] = $parts['port'];
                }
                if (isset($parts['path']) && in_array($parts['scheme'], ['https', 'h3'], true)) {
                    $server['path'] = $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
                }
            }
            if (isset($server['address_resolver'])) {
                $resolver = ['server' => $server['address_resolver']];
                if (isset($server['address_strategy'])) {
                    $resolver['strategy'] = $server['address_strategy'];
                }
                $server['domain_resolver'] = $resolver;
            }
            unset($server['address'], $server['address_resolver'], $server['address_strategy'], $server['strategy']);
            $config['dns']['servers'][$index] = $server;
        }
        if (isset($config['dns']['servers'])) {
            $config['dns']['servers'] = array_values($config['dns']['servers']);
        }

        $rules = [];
        foreach ($config['dns']['rules'] ?? [] as $rule) {
            if (($rule['outbound'] ?? null) === ['any'] || ($rule['outbound'] ?? null) === 'any') {
                // 旧模板用此规则解析节点域名；新内核由默认解析器表达同一意图。
                $config['route']['default_domain_resolver'] ??= $rule['server'];
                continue;
            }
            if (isset($rcodeServers[$rule['server'] ?? ''])) {
                $rule['action'] = 'predefined';
                $rule['rcode'] = $rcodeServers[$rule['server']];
                unset($rule['server']);
            }
            $rules[] = $rule;
        }
        if (isset($config['dns']['rules'])) {
            $config['dns']['rules'] = $rules;
        }
        if (isset($rcodeServers[$config['dns']['final'] ?? ''])) {
            $config['dns']['rules'][] = ['action' => 'predefined', 'rcode' => $rcodeServers[$config['dns']['final']]];
            unset($config['dns']['final']);
        }
        return $config;
    }
}
