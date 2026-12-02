<?php

namespace Plugin\ProviderBridge\Controllers\Admin;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Models\ExtTrafficSnapshot;
use Plugin\ProviderBridge\Models\ExtWebhookEvent;
use Plugin\ProviderBridge\Services\BillingMonitor;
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
}
