<?php

namespace Plugin\AdminMenuLinks\Middleware;

use Closure;
use Illuminate\Http\Request;
use Plugin\AdminMenuLinks\Services\MenuRegistry;
use Symfony\Component\HttpFoundation\Response;

class InjectAdminMenuLinks
{
    public function __construct(private readonly MenuRegistry $menus)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$request->isMethod('GET') || !$response->isSuccessful()
            || !str_contains(strtolower($response->headers->get('Content-Type', '')), 'text/html')) {
            return $response;
        }

        $html = $response->getContent();
        if (!is_string($html) || str_contains($html, 'id="plugin-admin-menu-links"')) {
            return $response;
        }

        $position = strripos($html, '</body>');
        if ($position === false || ($links = $this->menus->all()) === []) {
            return $response;
        }

        // 仅输出菜单地址，不输出插件配置、密钥或登录凭据。
        $json = json_encode($links, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        $version = substr(hash_file('sha256', dirname(__DIR__) . '/resources/assets/admin-menu-links.js'), 0, 12);
        $scripts = '<script id="plugin-admin-menu-links" type="application/json">' . $json . '</script>'
            . '<script src="/plugin/admin-menu-links/menu-links.js?v=' . $version . '" defer></script>';

        $response->setContent(substr_replace($html, $scripts, $position, 0));
        $response->headers->remove('Content-Length');
        $response->headers->remove('ETag');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
