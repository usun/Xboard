<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\Plugin;
use Plugin\ProviderBridge\Models\ExtProvider;

/**
 * 插件与供应商运行状态检查。
 *
 * 队列任务可能在上游任务派发后、插件停用后才执行；执行前必须重新确认
 * 目标状态，避免停用后旧任务重建账户或恢复权限（PROJECT_SPEC 2.3）。
 */
class PluginState
{
    public static function isEnabled(): bool
    {
        try {
            return (bool) Plugin::query()
                ->where('code', ProviderService::PLUGIN_CODE)
                ->where('is_enabled', true)
                ->exists();
        } catch (\Throwable) {
            // 安装前或数据库不可用时按未启用处理，避免旧任务误操作。
            return false;
        }
    }

    public static function isVoxActive(): bool
    {
        return self::isProviderActive(ProviderService::VOX_CODE);
    }

    /**
     * 指定供应商是否处于可执行业务的状态（启用且已配置凭证）。
     */
    public static function isProviderActive(string $code): bool
    {
        try {
            $provider = ExtProvider::query()
                ->where('code', $code)
                ->first();

            return $provider !== null
                && ($provider->status ?? 'active') === 'active'
                && !empty($provider->api_key);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 队列任务是否应继续执行业务动作。
     */
    public static function canRunBusinessJob(): bool
    {
        return self::isEnabled() && self::isVoxActive();
    }
}
