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
}
