<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Models\ExtSyncLog;
use Plugin\ProviderBridge\Models\ExtUserBinding;

class ShowBindingsCommand extends Command
{
    protected $signature = 'provider-bridge:bindings';

    protected $description = '查看用户绑定与最近同步日志';

    public function handle(): int
    {
        $bindings = ExtUserBinding::query()->orderBy('id')->get();

        $this->info(sprintf('用户绑定（共 %d 条）', $bindings->count()));
        $this->table(
            ['id', 'provider', 'xboard_user', 'external_id', 'vox_user', 'status', 'last_synced_at'],
            $bindings->map(fn ($b) => [
                $b->id,
                $b->provider_id,
                $b->xboard_user_id,
                $b->external_id,
                $b->vox_user_id,
                $b->status,
                (string) $b->last_synced_at,
            ])->all()
        );

        $logs = ExtSyncLog::query()->latest('id')->limit(10)->get();

        $this->info('最近同步日志（10 条）');
        $this->table(
            ['id', 'type', 'task_key', 'status', 'attempts', 'error_code', 'action', 'finished_at'],
            $logs->map(fn ($l) => [
                $l->id,
                $l->task_type,
                $l->task_key,
                $l->status,
                $l->attempts,
                $l->error_code ?? '-',
                $l->context['action'] ?? '-',
                (string) $l->finished_at,
            ])->all()
        );

        return 0;
    }
}
