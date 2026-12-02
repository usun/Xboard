<?php

namespace Plugin\AdminMenuLinks;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\Route;
use Plugin\AdminMenuLinks\Middleware\InjectAdminMenuLinks;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $adminPath = trim((string) admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))
        ), '/');

        // 插件在全局初始化中加载，此时尚未匹配路由；只增强管理端入口的响应。
        foreach (Route::getRoutes() as $route) {
            if (trim($route->uri(), '/') === $adminPath && in_array('GET', $route->methods(), true)) {
                if (!in_array(InjectAdminMenuLinks::class, $route->middleware(), true)) {
                    $route->middleware(InjectAdminMenuLinks::class);
                    // Octane 可能已经处理过该路由，新增中间件后需重新计算执行栈。
                    $route->computedMiddleware = null;
                }
            }
        }
    }
}
