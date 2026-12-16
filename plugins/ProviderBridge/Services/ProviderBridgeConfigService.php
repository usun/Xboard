<?php

namespace Plugin\ProviderBridge\Services;

use App\Services\Plugin\PluginConfigService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 覆盖核心插件配置服务，实现「配置页保存即同步」。
 *
 * 核心 PluginController@updateConfig 与 PluginConfigService::updateConfig
 * 都不触发任何 Hook，插件无法直接感知配置保存动作。这里通过容器绑定替换
 * PluginConfigService，在 provider_bridge 的配置写入数据库后立即把
 * vox_api_key / vox_api_base_url / vox_webhook_secret 同步到 ext_providers。
 *
 * 其他插件的配置保存仍走父类实现，行为不变。
 */
class ProviderBridgeConfigService extends PluginConfigService
{
    public function updateConfig(string $pluginCode, array $config): bool
    {
        $result = parent::updateConfig($pluginCode, $config);

        if ($pluginCode === 'provider_bridge') {
            try {
                app(ProviderService::class)->syncVoxConfigFromPlugin();
            } catch (Throwable $e) {
                // 同步失败不影响配置页「保存成功」的响应，业务读取前会再次尝试。
                Log::warning('ProviderBridge 配置保存后同步 ext_providers 失败', [
                    'error_type' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }
}
