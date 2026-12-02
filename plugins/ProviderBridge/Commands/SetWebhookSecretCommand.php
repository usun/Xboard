<?php

namespace Plugin\ProviderBridge\Commands;

use Illuminate\Console\Command;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Services\ProviderService;

/**
 * 保存 Vox Webhook 验签密钥（加密入库，不写入插件 config.json）。
 */
class SetWebhookSecretCommand extends Command
{
    protected $signature = 'provider-bridge:set-webhook-secret {--secret= : HMAC 签名密钥，不传则交互输入}';

    protected $description = '设置 Vox Webhook HMAC-SHA256 验签密钥（加密存储）';

    public function handle(ProviderService $providerService): int
    {
        $secret = (string) ($this->option('secret') ?: $this->secret('请输入 Vox Webhook 签名密钥（输入不回显）'));

        if (trim($secret) === '') {
            $this->error('密钥不能为空');
            return 1;
        }

        $provider = ExtProvider::query()->firstOrCreate(
            ['code' => ProviderService::VOX_CODE],
            [
                'name' => 'Vox',
                'base_url' => $providerService->voxBaseUrl(),
                'status' => 'active',
            ]
        );

        $provider->forceFill(['webhook_secret' => trim($secret)])->save();

        $this->info('Webhook 密钥已保存（加密存储）。');
        $this->line('回调地址：' . url('api/v1/provider-bridge/webhook/vox'));
        $this->line('请确保该地址为公网 HTTPS，并在 Vox 后台 Webhooks 页面订阅所需事件。');

        return 0;
    }
}
