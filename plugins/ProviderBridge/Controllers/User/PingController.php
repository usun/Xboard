<?php

namespace Plugin\ProviderBridge\Controllers\User;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;

class PingController extends PluginController
{
    /**
     * 用户侧连通性测试：验证插件路由与 Xboard 登录态鉴权是否正常。
     */
    public function ping(Request $request)
    {
        $user = $request->user();

        return $this->success([
            'plugin' => 'provider_bridge',
            'authenticated' => true,
            'user_id' => $user?->id,
            'message' => 'ProviderBridge user API OK',
        ]);
    }
}
