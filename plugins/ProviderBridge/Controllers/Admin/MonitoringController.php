<?php

namespace Plugin\ProviderBridge\Controllers\Admin;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Jobs\ProcessVoxWebhook;
use Plugin\ProviderBridge\Jobs\ReconcileEntitlements;
use Plugin\ProviderBridge\Models\ExtTrafficSnapshot;
use Plugin\ProviderBridge\Models\ExtWebhookEvent;
use Plugin\ProviderBridge\Services\BillingMonitor;
use Plugin\ProviderBridge\Services\PluginState;
use Throwable;

/**
 * 管理侧监控：上游余额、共享流量账本、Webhook 事件日志（PROJECT_SPEC 13）。
 */
class MonitoringController extends PluginController
{
    /**
     * 渲染运营监控独立管理页（同源，共享管理端 access_token）。
     *
     * 数据接口沿用 api.php 中的 /api/v1/provider-bridge/admin/{billing,traffic,webhooks}。
     */
    public function show()
    {
        return view('ProviderBridge::monitoring', [
            'apiBase' => '/api/v1/provider-bridge/admin',
            'loginUrl' => '/api/v2/passport/auth/login',
        ]);
    }

    /**
     * 上游余额与成本。
     */
    public function billing(Request $request, BillingMonitor $monitor)
    {
        try {
            return $this->success($monitor->check());
        } catch (Throwable $e) {
            return $this->fail([502, '余额查询失败: ' . mb_substr($e->getMessage(), 0, 120)]);
        }
    }

    /**
     * 用户共享流量账本（每个用户最近一条快照）。
     */
    public function traffic(Request $request)
    {
        $limit = max(1, min(200, (int) $request->query('limit', 50)));

        $rows = ExtTrafficSnapshot::query()
            ->whereIn('id', function ($query) {
                $query->selectRaw('MAX(id)')
                    ->from('ext_traffic_snapshots')
                    ->groupBy('provider_id', 'xboard_user_id');
            })
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn ($s) => [
                'xboard_user_id' => $s->xboard_user_id,
                'external_id' => $s->external_id,
                'quota_bytes' => $s->quota_bytes,
                'self_used_bytes' => $s->self_used_bytes,
                'vox_used_bytes' => $s->vox_used_bytes,
                'vox_month_used_bytes' => $s->vox_month_used_bytes,
                'remaining_bytes' => $s->remaining_bytes,
                'vox_traffic_limit_gb' => $s->vox_traffic_limit_gb,
                'action' => $s->action,
                'cycle_started_at' => $s->cycle_started_at?->toDateTimeString(),
                'cycle_ends_at' => $s->cycle_ends_at?->toDateTimeString(),
                'sampled_at' => $s->sampled_at?->toDateTimeString(),
            ]);

        return $this->success(['items' => $rows]);
    }

    /**
     * Webhook 事件日志（不含任何密钥）。
     */
    public function webhooks(Request $request)
    {
        $limit = max(1, min(200, (int) $request->query('limit', 50)));

        $rows = ExtWebhookEvent::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'event_id' => $e->event_id,
                'event_type' => $e->event_type,
                'status' => $e->status,
                'attempts' => $e->attempts,
                'error_code' => $e->error_code,
                'received_at' => $e->received_at?->toDateTimeString(),
                'processed_at' => $e->processed_at?->toDateTimeString(),
            ]);

        return $this->success(['items' => $rows]);
    }

    /**
     * 手动触发全量权益对账（异步执行，复用命令逻辑）。
     */
    public function reconcile()
    {
        if (!PluginState::canRunBusinessJob()) {
            return $this->fail([409, '插件或 Vox 供应商未启用，无法执行对账']);
        }

        ReconcileEntitlements::dispatch();

        return $this->success([
            'queued' => true,
            'message' => '权益对账任务已加入队列',
        ]);
    }

    /**
     * 重试 Webhook 事件。
     *
     * 传 id 时重试单条；不传时重试最近的失败事件。已处理/已忽略事件不重试，
     * 处理任务本身会以当前状态为准，重复执行安全。
     */
    public function retryWebhooks(Request $request)
    {
        if (!PluginState::canRunBusinessJob()) {
            return $this->fail([409, '插件或 Vox 供应商未启用，无法重试 Webhook']);
        }

        $request->validate(['id' => 'sometimes|integer|min:1']);

        $id = $request->input('id');

        if ($id !== null) {
            $events = ExtWebhookEvent::query()
                ->whereKey((int) $id)
                ->whereNotIn('status', [ExtWebhookEvent::STATUS_PROCESSED, ExtWebhookEvent::STATUS_IGNORED])
                ->get(['id']);
        } else {
            $events = ExtWebhookEvent::query()
                ->where('status', ExtWebhookEvent::STATUS_FAILED)
                ->orderBy('id')
                ->limit(100)
                ->get(['id']);
        }

        foreach ($events as $event) {
            ProcessVoxWebhook::dispatch((int) $event->id);
        }

        return $this->success([
            'queued' => $events->count(),
            'message' => $events->isEmpty() ? '没有可重试的 Webhook 事件' : 'Webhook 重试任务已加入队列',
        ]);
    }
}
