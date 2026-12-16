<?php

namespace Plugin\ProviderBridge\Protocols;

use App\Support\ProtocolManager;

/** 集中维护已核验发行版本的协议注册兼容层。 */
final class ProtocolRegistrar
{
    public static function register(array $additionalClasses): void
    {
        $manager = app('protocols.manager');
        $classes = $manager->getProtocolClasses();
        $merged = array_values(array_unique([...$classes, ...$additionalClasses]));
        if ($merged === $classes) {
            return;
        }

        // 当前发行版本没有协议注册 API；仅扩展插件处理器，不修改核心文件。
        $property = new \ReflectionProperty(ProtocolManager::class, 'protocolClasses');
        $property->setAccessible(true);
        $property->setValue($manager, $merged);
        // 插件加载前可能已解析过标识集合，更新后让当前请求重新读取。
        app()->forgetInstance('protocols.flags');
    }
}
