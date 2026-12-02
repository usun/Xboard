<?php

namespace Plugin\ProviderBridge\Controllers\Webhook;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Providers\Vox\VoxWebhookVerifier;
use Plugin\ProviderBridge\Services\ProviderService;
use Plugin\ProviderBridge\Services\WebhookHandler;
use Throwable;

/**
 * Vox Webhook 入口（公网 HTTPS，无需登录态）。
 *
 * 处理顺序：验签（原始 body）→ 快速入库 → 派发队列 → 返回 2xx。
 * 必须在 Vox 要求的 10 秒窗口内返回，绝不在回调中调用其他 Vox API。
 */
class VoxController extends PluginController
{
    /** 请求体上限（字节），超出直接拒绝 */
    private const MAX_BODY_BYTES = 262144;

    public function handle(Request $request, ProviderService $providerService, WebhookHandler $handler)
    {
        $raw = $request->getContent();

        if ($raw === '' || strlen($raw) > self::MAX_BODY_BYTES) {
            return response()->json(['status' => 'fail', 'message' => 'invalid body'], 400);
        }

        try {
            $provider = $providerService->getVoxProvider();
        } catch (\RuntimeException) {
            return response()->json(['status' => 'fail', 'message' => 'provider not configured'], 503);
        }

        $verifier = new VoxWebhookVerifier((string) ($provider->webhook_secret ?? ''));

        if (!$verifier->verify($raw, $request->header('X-Vox-Signature'))) {
            Log::warning('ProviderBridge webhook signature rejected', [
                'ip' => $request->ip(),
                'event' => $request->header('X-Vox-Event'),
            ]);

            return response()->json(['status' => 'fail', 'message' => 'invalid signature'], 401);
        }

        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            return response()->json(['status' => 'fail', 'message' => 'invalid json'], 400);
        }

        try {
            $result = $handler->receive($payload);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['status' => 'fail', 'message' => $e->getMessage()], 400);
        } catch (Throwable $e) {
            // 入库失败返回 5xx，交由上游按退避策略重试
            Log::error('ProviderBridge webhook receive failed', [
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);

            return response()->json(['status' => 'fail', 'message' => 'internal error'], 500);
        }

        return response()->json([
            'status' => 'success',
            'event_id' => $result['event']->event_id,
            'duplicate' => $result['duplicate'],
        ]);
    }
}
