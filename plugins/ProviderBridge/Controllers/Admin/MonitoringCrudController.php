<?php

namespace Plugin\ProviderBridge\Controllers\Admin;

use App\Http\Controllers\PluginController;
use Illuminate\Http\Request;
use Plugin\ProviderBridge\Models\ExtTrafficSnapshot;
use Plugin\ProviderBridge\Models\ExtWebhookEvent;

/**
 * 供 Xboard 管理端侧边栏菜单（config.json 的 admin_menus + admin_crud）调用的监控接口。
 *
 * 管理端通用 CRUD 只能渲染「单一表格」，因此这里保留两个只读表格：
 * - traffic  共享流量账本（每个用户最近一条快照）
 * - webhooks Webhook 事件日志
 *
 * 契约与 admin SPA 的 pluginCrud 组件一致：
 * - list 返回 {data: [...], total: n}，分页参数 current/pageSize/search/sort_field/sort_order
 * - 只读：config.json 中 actions.create/edit/delete 均为 false，不提供 save/delete 接口。
 *
 * 数值列（字节/金额）在服务端预格式化为友好文本，避免前端显示原始大整数。
 */
class MonitoringCrudController extends PluginController
{
    public function trafficList(Request $request)
    {
        $request->validate(['email' => 'sometimes|nullable|string|max:255', 'search' => 'sometimes|nullable|string|max:255']);
        $current = max(1, (int) $request->input('current', 1));
        $pageSize = max(1, min(200, (int) $request->input('pageSize', 20)));

        $query = ExtTrafficSnapshot::query()->with('user:id,email')
            ->whereIn('id', function ($sub) {
                $sub->selectRaw('MAX(id)')
                    ->from('ext_traffic_snapshots')
                    ->groupBy('provider_id', 'xboard_user_id');
            });

        if ($email = trim((string) $request->input('email', ''))) {
            $query->whereHas('user', fn ($q) => $q->where('email', 'like', '%' . $email . '%'));
        }
        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('external_id', 'like', '%' . $search . '%')
                    ->orWhereHas('user', fn ($user) => $user->where('email', 'like', '%' . $search . '%'))
                    ->orWhereRaw('CAST(xboard_user_id AS CHAR) LIKE ?', ['%' . $search . '%']);
            });
        }

        $total = (clone $query)->count();

        $sortField = (string) $request->input('sort_field', 'id');
        $sortOrder = $request->input('sort_order', 'desc') === 'asc' ? 'asc' : 'desc';

        if (in_array($sortField, ['id', 'xboard_user_id'], true)) {
            $query->orderBy($sortField, $sortOrder);
        } else {
            $query->orderByDesc('id');
        }

        $rows = $query
            ->forPage($current, $pageSize)
            ->get()
            ->map(fn (ExtTrafficSnapshot $s) => [
                'id' => $s->id,
                'xboard_user_id' => $s->xboard_user_id,
                'email' => $s->user?->email,
                'external_id' => $s->external_id ?? '',
                // 同一行统一单位，避免 1 GiB 与 1,010 MiB 的数字造成余额更大的错觉。
                'quota' => self::fmtBytes($s->quota_bytes, true),
                'self_used' => self::fmtBytes($s->self_used_bytes, true),
                'vox_used' => self::fmtBytes($s->vox_used_bytes, true),
                'vox_month_used' => self::fmtBytes($s->vox_month_used_bytes, true),
                'remaining' => self::fmtBytes($s->remaining_bytes, true),
                'vox_limit' => $s->vox_traffic_limit_gb !== null
                    ? number_format((float) $s->vox_traffic_limit_gb, 1) . ' GB'
                    : '',
                'action' => $s->action ?? '',
                'sampled_at' => $s->sampled_at?->toDateTimeString() ?? '',
            ]);

        return response()->json(['data' => $rows->all(), 'total' => $total])
            ->header('Cache-Control', 'private, no-store');
    }

    public function webhooksList(Request $request)
    {
        $current = max(1, (int) $request->input('current', 1));
        $pageSize = max(1, min(200, (int) $request->input('pageSize', 20)));

        $query = ExtWebhookEvent::query();

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('event_id', 'like', '%' . $search . '%')
                    ->orWhere('event_type', 'like', '%' . $search . '%')
                    ->orWhere('error_code', 'like', '%' . $search . '%');
            });
        }

        $total = (clone $query)->count();

        $sortField = (string) $request->input('sort_field', 'id');
        $sortOrder = $request->input('sort_order', 'desc') === 'asc' ? 'asc' : 'desc';

        if (in_array($sortField, ['id', 'attempts'], true)) {
            $query->orderBy($sortField, $sortOrder);
        } else {
            $query->orderByDesc('id');
        }

        $rows = $query
            ->forPage($current, $pageSize)
            ->get()
            ->map(fn (ExtWebhookEvent $e) => [
                'id' => $e->id,
                'event_id' => $e->event_id ?? '',
                'event_type' => $e->event_type ?? '',
                'status' => $e->status ?? '',
                'attempts' => (int) $e->attempts,
                'error_code' => $e->error_code ?? '',
                'received_at' => $e->received_at?->toDateTimeString() ?? '',
                'processed_at' => $e->processed_at?->toDateTimeString() ?? '',
            ]);

        return response()->json(['data' => $rows->all(), 'total' => $total]);
    }

    private static function fmtBytes(?int $bytes, bool $fixedUnit = false): string
    {
        if ($bytes === null) {
            return '—';
        }

        if ($fixedUnit) {
            return number_format($bytes / (1024 ** 3), 3) . ' GiB';
        }

        $n = $bytes;
        $sign = $n < 0 ? '-' : '';
        $n = abs($n);

        $gb = $n / 1024 / 1024 / 1024;
        if ($gb >= 1) {
            return $sign . number_format($gb, 2) . ' GB';
        }

        $mb = $n / 1024 / 1024;
        if ($mb >= 1) {
            return $sign . number_format($mb, 2) . ' MB';
        }

        return $sign . number_format($n / 1024, 1) . ' KB';
    }
}
