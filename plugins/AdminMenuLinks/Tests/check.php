<?php

// 在 Xboard 容器内执行：php plugins/AdminMenuLinks/Tests/check.php。
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Plugin\AdminMenuLinks\Middleware\InjectAdminMenuLinks;
use Plugin\AdminMenuLinks\Services\MenuRegistry;

$checks = 0;
$check = function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('检查失败：' . $message);
    }
    $checks++;
};

$registry = $app->make(MenuRegistry::class);
$menu = ['path' => '/custom/', 'url' => '/admin/custom'];
$link = $registry->fromMenu('example', $menu);
$check($link === ['route' => '/plugins/example/custom', 'url' => '/admin/custom', 'target' => '_self'], '站内菜单与默认打开方式');
$check($registry->fromMenu('example', $menu + ['target' => '_blank'])['target'] === '_blank', '新标签页');
$check($registry->fromMenu('example', $menu + ['target' => 'named-window'])['target'] === '_self', '不支持的 target 回退');
$check($registry->fromMenu('example', ['path' => 'report']) === null, '原有 CRUD 菜单不参与跳转');

foreach (['', 'relative/page', '//example.com/page', 'javascript:alert(1)', 'data:text/html,test', 'https://user:pass@example.com', "/admin/\npage", '/\\example.com'] as $url) {
    $check($registry->fromMenu('example', ['path' => 'report', 'url' => $url]) === null, '拒绝无效地址');
}
foreach (['https://example.com/report', 'http://localhost:7001/report', '/report?tab=traffic#details'] as $url) {
    $check($registry->fromMenu('example', ['path' => 'report', 'url' => $url]) !== null, '支持的 HTTP 或站内地址');
}

$fakeRegistry = new class($app->make(App\Services\Plugin\PluginManager::class)) extends MenuRegistry {
    public function all(): array
    {
        return [['route' => '/plugins/example/custom', 'url' => '/custom?x=</script>', 'target' => '_blank']];
    }
};
$middleware = new InjectAdminMenuLinks($fakeRegistry);
$request = Request::create('/test-admin');
$response = $middleware->handle($request, fn () => new Response('<html><body>管理端</body></html>', 200, [
    'Content-Type' => 'text/html', 'Content-Length' => '100', 'ETag' => 'old',
]));
$html = $response->getContent();
$check(substr_count($html, 'id="plugin-admin-menu-links"') === 1, '脚本配置只注入一次');
$check(strpos($html, 'id="plugin-admin-menu-links"') < strpos($html, '</body>'), '脚本放在 body 内');
$check(!str_contains($html, '/custom?x=</script>'), '菜单 JSON 转义脚本结束标签');
$check(str_contains($html, '/plugin/admin-menu-links/menu-links.js?v='), '脚本内容版本号');
$check(!$response->headers->has('Content-Length') && !$response->headers->has('ETag'), '移除过期的响应校验信息');
$check($response->headers->hasCacheControlDirective('no-store'), '管理端菜单不缓存');
$check($middleware->handle($request, fn () => $response)->getContent() === $html, '重复经过中间件不会重复注入');

foreach ([new Response('{}', 200, ['Content-Type' => 'application/json']), new Response('失败', 500, ['Content-Type' => 'text/html']), new Response('<div>片段</div>', 200, ['Content-Type' => 'text/html'])] as $response) {
    $before = $response->getContent();
    $check($middleware->handle($request, fn () => $response)->getContent() === $before, '其他响应保持原样');
}

$emptyRegistry = new class($app->make(App\Services\Plugin\PluginManager::class)) extends MenuRegistry {
    public function all(): array { return []; }
};
$original = '<html><body>管理端</body></html>';
$response = (new InjectAdminMenuLinks($emptyRegistry))->handle($request, fn () => new Response($original, 200, ['Content-Type' => 'text/html']));
$check($response->getContent() === $original, '没有有效菜单或适配插件停用时不注入');

echo '全部通过，共 ' . $checks . ' 项后端检查；未修改业务数据。' . PHP_EOL;
