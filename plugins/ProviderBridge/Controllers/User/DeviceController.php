<?php

namespace Plugin\ProviderBridge\Controllers\User;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Models\ExtSyncLog;
use Plugin\ProviderBridge\Services\AccountManager;
use Plugin\ProviderBridge\Services\ProviderService;
use Throwable;

/**
 * 用户侧设备管理（使用 Vox 原生每用户最多 5 台设备能力）。
 * 设备密钥由上游管理，本地不保存任何密钥。
 */
class DeviceController extends PluginController
{
    public function __construct(
        private readonly ProviderService $providerService,
    ) {
    }

    public function index(Request $request)
    {
        try {
            $client = $this->providerService->getVoxClient();
            $binding = (new AccountManager($client, $this->providerService->getVoxProvider()))
                ->ensureBinding($request->user());
            $data = $client->getDevices($binding->external_id);
        } catch (Throwable $e) {
            return $this->fail([502, '设备查询失败，请稍后重试']);
        }

        return $this->success([
            'max_devices' => $data['max_devices'] ?? 5,
            'devices' => array_map(fn ($d) => [
                'device' => $d['device'] ?? null,
                'online' => $d['online'] ?? false,
                'last_seen_at' => $d['last_seen_at'] ?? null,
                'last_location' => $d['last_location'] ?? null,
            ], (array) ($data['devices'] ?? [])),
        ]);
    }

    /**
     * 重置设备：吊销该设备密钥，下次请求配置时下发新密钥。
     * 注意这是"重置密钥"而非"删除设备条目"。
     */
    public function destroy(Request $request, int $device)
    {
        try {
            $client = $this->providerService->getVoxClient();
            $binding = (new AccountManager($client, $this->providerService->getVoxProvider()))
                ->ensureBinding($request->user());
            $client->resetDevice($binding->external_id, $device);
        } catch (Throwable $e) {
            return $this->fail([502, '设备重置失败，请稍后重试']);
        }

        try {
            ExtSyncLog::query()->create([
                'task_type' => 'device_reset',
                'task_key' => 'user:' . $request->user()->id . ':device:' . $device,
                'status' => 'success',
                'attempts' => 1,
                'context' => [
                    'user_id' => $request->user()->id,
                    'device' => $device,
                ],
                'started_at' => now(),
                'finished_at' => now(),
            ]);
        } catch (Throwable) {
            // 审计失败不影响主流程
        }

        return $this->success(['message' => "设备 {$device} 已重置，重新获取配置即下发新密钥"]);
    }
}
