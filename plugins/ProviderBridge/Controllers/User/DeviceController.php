<?php

namespace Plugin\ProviderBridge\Controllers\User;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Models\ExtSyncLog;
use Plugin\ProviderBridge\Services\AccountManager;
use Plugin\ProviderBridge\Services\DeviceAccessService;
use Plugin\ProviderBridge\Services\PlanAccessManager;
use Plugin\ProviderBridge\Services\ProviderService;
use Plugin\ProviderBridge\Services\VoxSubscriptionAdapter;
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
        $access = app(PlanAccessManager::class)->resolveAccess($request->user());
        if (!$access) {
            return $this->fail([403, '当前套餐无 Vox 权益']);
        }

        try {
            $client = $this->providerService->getVoxClient();
            $binding = (new AccountManager($client, $this->providerService->getVoxProvider()))
                ->findBinding($request->user());
            $data = $binding ? $client->getDevices($binding->external_id) : ['devices' => []];
            $policy = app(DeviceAccessService::class);
            $providerLimit = $binding ? $policy->providerLimit($data) : null;
            $demo = $client->cachedDemoMode();
            $maxDevices = $policy->effectiveLimit($policy->planLimit($access), $providerLimit, $demo);
        } catch (VoxApiException $e) {
            return $this->fail([$e->responseStatus(), $e->userMessage()]);
        } catch (Throwable $e) {
            return $this->fail([502, '设备查询失败，请稍后重试']);
        }

        return $this->success([
            'max_devices' => $maxDevices,
            'provider_max_devices' => $providerLimit,
            'plan_max_devices' => $policy->planLimit($access),
            'binding_exists' => $binding !== null,
            'demo' => $demo,
            'limit_confirmed' => $binding !== null && ($maxDevices <= 2 || $demo !== null),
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
        if ($device < 1 || $device > 5) {
            return $this->fail([422, '设备编号必须为 1 至 5 的整数']);
        }
        $access = app(PlanAccessManager::class)->resolveAccess($request->user());
        if (!$access) {
            return $this->fail([403, '当前套餐无 Vox 权益']);
        }

        try {
            $client = $this->providerService->getVoxClient();
            $binding = (new AccountManager($client, $this->providerService->getVoxProvider()))
                ->findBinding($request->user());
            if (!$binding) {
                return $this->fail([404, '上游账户尚未建立，无需重置设备']);
            }
            $client->resetDevice($binding->external_id, $device);
        } catch (VoxApiException $e) {
            return $this->fail([$e->responseStatus(), $e->userMessage()]);
        } catch (Throwable $e) {
            return $this->fail([502, '设备重置失败，请稍后重试']);
        }

        try {
            app(VoxSubscriptionAdapter::class)->forgetConfigCache($binding->external_id, $access['locations']);
        } catch (Throwable) {
            // 远端重置已完成，缓存清理失败不得把主操作误报为失败；旧缓存至多保留 60 秒。
            Log::warning('设备已重置，但订阅短缓存清理失败', ['user_id' => $request->user()->id]);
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
