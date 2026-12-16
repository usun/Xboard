<?php

namespace Plugin\ProviderBridge\Controllers;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Services\PluginState;
use Plugin\ProviderBridge\Services\ProviderService;

/**
 * 用户端能力发现。
 *
 * 公网只读接口：插件停用后路由不再注册，用户端收到 404 即回退原生接口。
 * 不返回任何凭证或上游配置。
 */
class CapabilitiesController extends PluginController
{
    public function index(Request $request)
    {
        $enabled = PluginState::isEnabled();
        $providerActive = $enabled && PluginState::isVoxActive();

        return $this->success([
            'plugin' => ProviderService::PLUGIN_CODE,
            'enabled' => $enabled,
            'provider_active' => $providerActive,
            'features' => [
                // 聚合查询仍须保留原生节点和已停用供应商的历史账本。
                'nodes' => $enabled,
                'traffic' => $enabled,
                'config' => $providerActive,
                'devices' => $providerActive,
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
