<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Contracts\ProviderInterface;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Services\ProviderService;

class TestUserLifecycleCommand extends Command
{
    protected $signature = 'provider-bridge:test-user-lifecycle {--external-id=}';

    protected $description = '在 Vox 上创建测试用户并验证 create/get/suspend/resume/delete 生命周期';

    public function handle(ProviderService $service): int
    {
        try {
            $client = $service->getVoxClient();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }

        $externalId = $this->option('external-id') ?: ('pb-test-' . substr(bin2hex(random_bytes(4)), 0, 8));

        try {
            // 1. 创建（traffic_limit_gb=1 控制演示模式额度消耗）
            $result = $client->createUser([
                'external_id' => $externalId,
                'label' => 'ProviderBridge lifecycle test',
                'traffic_limit_gb' => 1,
            ]);
            $user = $result['user'];
            $this->info(sprintf(
                'create : external_id=%s status=%s created=%s',
                $user->externalId,
                $user->status,
                var_export($result['created'], true)
            ));

            // 2. 查询
            $user = $client->getUser($externalId);
            $this->line(sprintf(
                'get    : status=%s max_devices=%d traffic_limit=%sGB',
                $user->status,
                $user->maxDevices,
                var_export($user->trafficLimitGb, true)
            ));

            // 3. 暂停（数秒内断开，停止计费）
            $user = $client->suspendUser($externalId);
            $this->line(sprintf('suspend: status=%s reason=%s', $user->status, var_export($user->suspendReason, true)));

            // 4. 恢复
            $user = $client->resumeUser($externalId);
            $this->line(sprintf('resume : status=%s', $user->status));

            // 5. 删除（不可逆；测试用户直接清理，避免占用演示模式 10 用户并发上限）
            if ($this->confirm("是否删除测试用户 {$externalId}？（不可逆）", true)) {
                $deleted = $client->deleteUser($externalId);
                $this->line('delete : ' . ($deleted ? '成功' : '失败'));
            } else {
                $this->warn("未删除。请记住 external_id: {$externalId}，稍后手动清理。");
            }
        } catch (VoxApiException $e) {
            $this->error('Vox API 错误: ' . $e->getMessage());
            $this->warn("如测试用户已创建且未清理，external_id 为: {$externalId}");

            return 1;
        }

        $this->info('用户生命周期测试完成');

        return 0;
    }
}
