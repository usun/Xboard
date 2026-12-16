<?php

namespace Plugin\ProviderBridge\Exceptions;

/**
 * Vox API 调用异常。
 *
 * 异常消息只包含状态码与错误码，不得包含 API Key 或配置正文。
 */
class VoxApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly string $detail = '',
    ) {
        parent::__construct($message, $httpStatus);
    }

    public function userMessage(): string
    {
        return match ($this->detail) {
            'trial_device_limit' => '上游演示模式最多支持 2 个设备槽位，请选择设备 1 或 2',
            'trial_account_limit', 'account_limit_reached' => '上游账户数量已达上限，请联系管理员',
            'trial_traffic_limit' => '上游演示流量额度已耗尽，请联系管理员',
            'insufficient_balance' => '上游可用余额不足，请联系管理员',
            'account_suspended' => '上游账户已暂停，请联系管理员核对权益',
            'partner_suspended' => '上游合作伙伴账户已暂停，请联系管理员',
            'device_limit_exceeded' => '所选设备编号超出当前套餐或上游允许的设备上限',
            'invalid_device' => '设备编号必须为 1 至 5 的整数',
            'device_not_found' => '指定的上游设备槽位不存在',
            'account_not_found' => '上游账户尚未建立，请联系管理员同步权益',
            'location_not_found', 'protocol_unavailable', 'bad_protocol' => '所选地区或协议暂不可用',
            'rate_limited' => '上游请求过于频繁，请稍后重试',
            'connection_error', 'temporarily_unavailable' => '上游连接暂不可用，请稍后重试',
            'invalid_api_key' => '上游鉴权失败，请联系管理员检查配置',
            'validation_error', 'invalid_response' => '上游接口响应异常，请联系管理员检查兼容性',
            default => '上游请求失败，请稍后重试或联系管理员',
        };
    }

    public function responseStatus(): int
    {
        if (in_array($this->httpStatus, [400, 403, 404, 422], true)) {
            return $this->httpStatus;
        }

        return in_array($this->httpStatus, [0, 429, 503], true) ? 503 : 502;
    }
}
