<?php

namespace Plugin\ProviderBridge\Controllers\Admin;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;

class PingController extends PluginController
{
    /**
     * 管理侧连通性测试：验证插件路由与管理员鉴权是否正常。
     */
    public function ping(Request $request)
    {
        $user = $request->user();

        return $this->success([
            'plugin' => 'provider_bridge',
            'authenticated' => true,
            'admin_id' => $user?->id,
            'message' => 'ProviderBridge admin API OK',
        ]);
    }
}
