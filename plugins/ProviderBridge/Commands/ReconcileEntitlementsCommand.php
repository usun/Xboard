<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Services\ProviderService;
use Plugin\ProviderBridge\Services\StateReconciler;
use Throwable;

/**
 * 权益对账：以 Xboard 当前权益与剩余额度为准修正所有绑定。
 *
 * 覆盖订单事件之外的场景：套餐过期、用户封禁、退款、上游月初自动恢复等。
 * 成本控制关键：无权益的 active 绑定必须及时 suspend（Vox 活跃即计费）；
 * 剩余额度为 0 的用户不得被恢复（PROJECT_SPEC 7.4）。
 */
class ReconcileEntitlementsCommand extends Command
{
    protected $signature = 'provider-bridge:reconcile-entitlements';

    protected $description = '扫描全部用户绑定，按 Xboard 当前权益与剩余额度修正上游用户状态';

    public function handle(ProviderService $providerService, StateReconciler $reconciler): int
    {
        try {
            $provider = $providerService->getVoxProvider();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }

        $stats = ['resumed' => 0, 'suspended' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];

        ExtUserBinding::query()
            ->where('provider_id', $provider->id)
            ->where('status', '!=', ExtUserBinding::STATUS_DELETED)
            ->orderBy('id')
            ->chunkById(200, function ($bindings) use ($reconciler, &$stats) {
                foreach ($bindings as $binding) {
                    try {
                        $action = $reconciler->reconcileUser((int) $binding->xboard_user_id, true);

                        if ($action === 'resumed') {
                            $stats['resumed']++;
                        } elseif ($action === 'suspended') {
                            $stats['suspended']++;
                        } elseif (in_array($action, ['skipped_no_traffic', 'no_binding', 'user_missing', 'no_provider'], true)) {
                            $stats['skipped']++;
                        } else {
                            $stats['unchanged']++;
                        }
                    } catch (Throwable $e) {
                        $stats['failed']++;
                        $this->warn(sprintf(
                            '  绑定 #%d (user=%d) 处理失败: %s',
                            $binding->id,
                            $binding->xboard_user_id,
                            mb_substr($e->getMessage(), 0, 120)
                        ));
                    }
                }
            });

        $this->table(
            ['resumed', 'suspended', 'unchanged', 'skipped', 'failed'],
            [[$stats['resumed'], $stats['suspended'], $stats['unchanged'], $stats['skipped'], $stats['failed']]]
        );

        return $stats['failed'] > 0 ? 1 : 0;
    }
}
