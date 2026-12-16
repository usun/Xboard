<?php

namespace Plugin\ProviderBridge\Controllers\Admin;

use App\Http\Controllers\PluginController;
use App\Models\User;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Services\TrafficReadService;

/** 管理员按注册邮箱查询账本并读取指定用户的统一流量明细。 */
class TrafficPageController extends PluginController
{
    public function show()
    {
        $securePath = trim((string) admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))
        ), '/');

        return view('ProviderBridge::traffic', [
            'apiBase' => '/api/v2/' . $securePath . '/plugin/provider-bridge',
            'loginUrl' => '/api/v2/passport/auth/login',
            'adminUrl' => '/' . $securePath,
        ]);
    }

    public function detail(Request $request, int $id, TrafficReadService $traffic)
    {
        $input = $request->validate(['days' => 'sometimes|integer|in:7,30,90']);
        $user = User::query()->findOrFail($id);
        $report = $traffic->forCustomer($user, (int) ($input['days'] ?? 30));

        return response()->json(['data' => [
            'user' => ['id' => $user->id, 'email' => $user->email],
            'traffic' => $report,
        ]])->header('Cache-Control', 'private, no-store');
    }
}
