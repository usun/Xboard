<?php

namespace Plugin\ProviderBridge\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Services\ProviderService;
use Plugin\ProviderBridge\Services\TrafficManager;
use Throwable;

/**
 * 统一流量账本同步：采样 Vox 用量、映射 Xboard 账期、下发共享额度。
 */
class SyncTrafficCommand extends Command
{
    protected $signature = 'provider-bridge:sync-traffic {--user= : 只同步指定 Xboard 用户 ID}';

    protected $description = '采样 Vox 流量并核算 Xboard 套餐共享额度（自有节点 + Vox）';

    public function handle(TrafficManager $manager, ProviderService $providerService): int
    {
        try {
            $provider = $providerService->getVoxProvider();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }

        $onlyUserId = $this->option('user');

        if ($onlyUserId !== null) {
            $user = User::query()->find((int) $onlyUserId);

            if (!$user) {
                $this->error("用户 #{$onlyUserId} 不存在");
                return 1;
            }

            try {
                $result = $manager->syncUser($user);
            } catch (Throwable $e) {
                $this->error('同步失败: ' . mb_substr($e->getMessage(), 0, 200));
                return 1;
            }

            $this->table(array_keys($result), [array_values($result)]);

            return 0;
        }

        $stats = ['synced' => 0, 'limit_updated' => 0, 'suspended' => 0, 'skipped' => 0, 'failed' => 0];

        ExtUserBinding::query()
            ->where('provider_id', $provider->id)
            ->where('status', '!=', ExtUserBinding::STATUS_DELETED)
            ->orderBy('id')
            ->chunkById(100, function ($bindings) use ($manager, &$stats) {
                $users = User::query()
                    ->whereIn('id', $bindings->pluck('xboard_user_id')->all())
                    ->get()
                    ->keyBy('id');

                foreach ($bindings as $binding) {
                    $user = $users->get($binding->xboard_user_id);

                    if (!$user) {
                        $stats['skipped']++;
                        continue;
                    }

                    try {
                        $status = $manager->syncUser($user)['status'];

                        if ($status === 'limit_updated') {
                            $stats['limit_updated']++;
                        } elseif ($status === 'suspended_exhausted') {
                            $stats['suspended']++;
                        } elseif (str_starts_with($status, 'skipped_')) {
                            $stats['skipped']++;
                        } else {
                            $stats['synced']++;
                        }
                    } catch (Throwable $e) {
                        $stats['failed']++;
                        $this->warn(sprintf(
                            '  用户 #%d 同步失败: %s',
                            $user->id,
                            mb_substr($e->getMessage(), 0, 120)
                        ));
                    }
                }
            });

        $pruned = $manager->prune();

        $this->table(
            ['synced', 'limit_updated', 'suspended', 'skipped', 'failed', 'pruned_snapshots'],
            [[$stats['synced'], $stats['limit_updated'], $stats['suspended'], $stats['skipped'], $stats['failed'], $pruned]]
        );

        return $stats['failed'] > 0 ? 1 : 0;
    }
}
