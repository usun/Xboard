<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Exceptions\VoxApiException;
use Plugin\ProviderBridge\Services\ProviderService;

use function Laravel\Prompts\password;

class TestConnectionCommand extends Command
{
    protected $signature = 'provider-bridge:test-connection {--api-key=}';

    protected $description = '测试 Vox API 连接并保存供应商配置（API Key 加密入库）';

    public function handle(ProviderService $service): int
    {
        $apiKey = $this->option('api-key') ?: password(label: '请输入 Vox API Key (vxk_...)');

        if (!is_string($apiKey) || $apiKey === '') {
            $this->error('未提供 API Key');
            return 1;
        }

        try {
            $info = $service->testConnection($apiKey);
        } catch (VoxApiException $e) {
            $this->error('连接失败: ' . $e->getMessage());
            return 1;
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return 1;
        }

        $this->info('连接成功，供应商配置已保存（api_key 已加密入库）');
        $this->line(json_encode($info, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return 0;
    }
}
