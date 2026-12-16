<?php

namespace Plugin\ProviderBridge\Services;

use Plugin\ProviderBridge\Models\ExtProviderLocation;

/** 仅在订阅输出时翻译地区名称，保留上游原始字段。 */
final class SubscriptionLocationName
{
    private const COUNTRIES = [
        'AU' => '澳大利亚', 'BR' => '巴西', 'CA' => '加拿大', 'FR' => '法国',
        'DE' => '德国', 'HK' => '香港', 'IN' => '印度', 'ID' => '印度尼西亚',
        'IE' => '爱尔兰', 'JP' => '日本', 'SG' => '新加坡', 'KR' => '韩国',
        'SE' => '瑞典', 'GB' => '英国', 'UK' => '英国', 'US' => '美国',
        'TW' => '台湾', 'CN' => '中国', 'NL' => '荷兰', 'CH' => '瑞士',
        'FI' => '芬兰', 'NO' => '挪威', 'DK' => '丹麦', 'ES' => '西班牙',
        'IT' => '意大利', 'PL' => '波兰', 'TR' => '土耳其', 'RU' => '俄罗斯',
        'TH' => '泰国', 'MY' => '马来西亚', 'VN' => '越南', 'PH' => '菲律宾',
        'AE' => '阿联酋', 'ZA' => '南非', 'NZ' => '新西兰', 'MX' => '墨西哥',
    ];

    private const CITIES = [
        'sydney' => '悉尼', 'são paulo' => '圣保罗', 'sao paulo' => '圣保罗',
        'montreal' => '蒙特利尔', 'montréal' => '蒙特利尔', 'paris' => '巴黎',
        'frankfurt' => '法兰克福', 'hong kong' => '香港', 'mumbai' => '孟买',
        'jakarta' => '雅加达', 'dublin' => '都柏林', 'tokyo' => '东京',
        'singapore' => '新加坡', 'seoul' => '首尔', 'stockholm' => '斯德哥尔摩',
        'london' => '伦敦', 'ohio' => '俄亥俄州', 'oregon' => '俄勒冈州',
        'virginia' => '弗吉尼亚州', 'osaka' => '大阪', 'taipei' => '台北',
        'amsterdam' => '阿姆斯特丹', 'los angeles' => '洛杉矶', 'new york' => '纽约',
        'san jose' => '圣何塞', 'chicago' => '芝加哥', 'seattle' => '西雅图',
        'toronto' => '多伦多', 'zurich' => '苏黎世', 'helsinki' => '赫尔辛基',
        'bangkok' => '曼谷', 'kuala lumpur' => '吉隆坡', 'istanbul' => '伊斯坦布尔',
    ];

    public static function forLocation(ExtProviderLocation $location): string
    {
        $code = strtoupper(trim((string) $location->country));
        $country = self::COUNTRIES[$code] ?? trim((string) $location->country_name);
        $city = trim((string) $location->city);
        if ($country === '') {
            // 字段缺失时保留原标签，避免把未知地区错误翻译成其他地区。
            return (string) $location->label;
        }
        if ($city === '') {
            return $country;
        }
        preg_match('/^(.*?)(\s+\d+)?$/u', $city, $parts);
        $base = trim($parts[1]);
        $suffix = $parts[2] ?? '';
        $translated = (self::CITIES[mb_strtolower($base)] ?? $base) . $suffix;
        return $translated === $country ? $country : $country . '（' . $translated . '）';
    }
}
