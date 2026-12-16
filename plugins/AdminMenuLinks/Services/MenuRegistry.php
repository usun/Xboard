<?php

namespace Plugin\AdminMenuLinks\Services;

use App\Models\Plugin as InstalledPlugin;
use App\Services\Plugin\PluginManager;

class MenuRegistry
{
    public function __construct(private readonly PluginManager $pluginManager)
    {
    }

    public function all(): array
    {
        $codes = InstalledPlugin::query()->where('is_enabled', true)->pluck('code');

        // 兼容长驻进程中已附加的中间件：禁用适配插件后立即停止注入。
        if (!$codes->contains('admin_menu_links')) {
            return [];
        }

        $links = [];
        foreach ($codes as $code) {
            $file = $this->pluginManager->getPluginPath($code) . '/config.json';
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }

            $config = json_decode(file_get_contents($file), true);
            if (!is_array($config) || !is_array($config['admin_menus'] ?? null)) {
                continue;
            }

            foreach ($config['admin_menus'] as $menu) {
                $link = is_array($menu) ? $this->fromMenu($code, $menu) : null;
                if ($link !== null) {
                    $links[] = $link;
                }
            }
        }

        return $links;
    }

    public function fromMenu(string $code, array $menu): ?array
    {
        if (!is_string($menu['path'] ?? null) || !is_string($menu['url'] ?? null)) {
            return null;
        }

        $path = trim($menu['path'], " /\t\n\r\0\x0B");
        $url = trim($menu['url']);
        if ($path === '' || $url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $local = str_starts_with($url, '/') && !str_starts_with($url, '//');
        $external = in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
        if (!$local && !$external) {
            return null;
        }

        $link = [
            'route' => '/plugins/' . $code . '/' . $path,
            'url' => $url,
            'target' => ($menu['target'] ?? '_self') === '_blank' ? '_blank' : '_self',
        ];
        if (($menu['redirect'] ?? false) === true && $local) {
            $link['redirect'] = true;
        }
        return $link;
    }
}
