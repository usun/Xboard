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
use Throwable;

/**
 * 用户侧配置接口（WireGuard / AmneziaWG 独立交付，PROJECT_SPEC 6.3）。
 *
 * 安全要求：
 * - 配置响应 no-store / no-cache
 * - 私钥与配置正文不落日志、缓存、审计
 * - 审计只记录用户、地区、时间、结果
 */
class ConfigController extends PluginController
{
    public function __construct(
        private readonly PlanAccessManager $accessManager,
        private readonly ProviderService $providerService,
    ) {
    }

    /**
     * 用户可用的 Vox 地区与协议。
     */
    public function locations(Request $request)
    {
        $access = $this->accessManager->resolveAccess($request->user());

        if (!$access) {
            return $this->fail([400, '当前套餐无 Vox 权益']);
        }

        return $this->success([
            'locations' => array_map(fn ($l) => [
                'location_id' => $l->location_id,
                'label' => $l->label,
                'country' => $l->country,
                'protocols' => $l->protocols,
            ], $access['locations']),
            'protocols' => $access['protocols'],
            'max_devices' => $access['mapping']->max_devices,
        ]);
    }

    /**
     * WireGuard 配置。
     */
    public function wireguard(Request $request)
    {
        return $this->deliverConfig($request, 'wireguard');
    }

    /**
     * AmneziaWG 配置。
     */
    public function amneziawg(Request $request)
    {
        return $this->deliverConfig($request, 'amneziawg');
    }

    private function deliverConfig(Request $request, string $protocol)
    {
        $user = $request->user();

        $data = $request->validate([
            'location' => ['required', 'string', 'max:64'],
            'device' => ['nullable', 'integer', 'min:1', 'max:5'],
        ]);

        $access = $this->accessManager->resolveAccess($user);

        $audit = fn (string $result, string $code = '') => $this->audit($user->id, $data['location'], $protocol, (int) ($data['device'] ?? 1), $result, $code);

        if (!$access) {
            $audit('denied_no_entitlement');
            return $this->fail([400, '当前套餐无 Vox 权益']);
        }

        if (!$this->accessManager->canAccessProtocol($access, $protocol)) {
            $audit('denied_protocol');
            return $this->fail([403, '当前套餐未授权该协议']);
        }

        if (!$this->accessManager->canAccessLocation($access, $data['location'])) {
            $audit('denied_location');
            return $this->fail([403, '当前套餐未授权该地区']);
        }

        try {
            $client = $this->providerService->getVoxClient();
            $account = new AccountManager($client, $this->providerService->getVoxProvider());
            $binding = $account->findBinding($user);
            app(DeviceAccessService::class)->assertAllowed($client, $access, $binding, (int) ($data['device'] ?? 1));
            $binding ??= $account->ensureBinding($user);

            $conf = $client->getConfig(
                $binding->external_id,
                $data['location'],
                $protocol,
                (int) ($data['device'] ?? 1),
                'conf'
            );
        } catch (VoxApiException $e) {
            $audit('error', $e->detail);
            return $this->fail([$e->responseStatus(), $e->userMessage()]);
        } catch (Throwable $e) {
            Log::warning('ProviderBridge config delivery failed', ['user_id' => $user->id]);
            $audit('error');
            return $this->fail([502, '配置获取失败，请稍后重试']);
        }

        $audit('success');

        // 敏感配置：禁止任何缓存
        return response($conf)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    /**
     * 审计日志：只记录用户、地区、协议、设备、结果，不记录配置正文。
     */
    private function audit(int $userId, string $location, string $protocol, int $device, string $result, string $code = ''): void
    {
        try {
            ExtSyncLog::query()->create([
                'task_type' => 'config_download',
                'task_key' => 'user:' . $userId . ':' . $protocol . ':' . $location . ':d' . $device,
                'status' => $result === 'success' ? 'success' : 'failed',
                'attempts' => 1,
                'error_code' => $code ?: null,
                'context' => [
                    'user_id' => $userId,
                    'location' => $location,
                    'protocol' => $protocol,
                    'device' => $device,
                    'result' => $result,
                ],
                'started_at' => now(),
                'finished_at' => now(),
            ]);
        } catch (Throwable) {
            // 审计失败不影响主流程
        }
    }
}
