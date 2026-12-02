<?php

namespace Plugin\ProviderBridge\Providers\Vox;

/**
 * Vox Webhook HMAC-SHA256 验签（PROJECT_SPEC 9.1）。
 *
 * 签名头格式：X-Vox-Signature: t=1760140800,v1=5b2d...
 * 计算方式：HMAC-SHA256(secret, t + "." + raw_body) 的十六进制值，
 * 必须使用收到的原始请求体，不能先反序列化再重新编码。
 */
class VoxWebhookVerifier
{
    /** 时间戳允许偏差（秒） */
    public const TOLERANCE_SECONDS = 300;

    public function __construct(private readonly string $secret)
    {
    }

    public function verify(string $rawBody, ?string $signatureHeader, ?int $now = null): bool
    {
        if ($this->secret === '' || $signatureHeader === null || $signatureHeader === '') {
            return false;
        }

        $parts = $this->parseHeader($signatureHeader);
        $t = $parts['t'] ?? '';
        $v1 = $parts['v1'] ?? '';

        if (!ctype_digit($t) || $v1 === '') {
            return false;
        }

        $now ??= time();

        if (abs($now - (int) $t) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $t . '.' . $rawBody, $this->secret);

        return hash_equals($expected, $v1);
    }

    /**
     * @return array<string, string>
     */
    private function parseHeader(string $header): array
    {
        $parts = [];

        foreach (explode(',', $header) as $piece) {
            $pair = explode('=', trim($piece), 2);
            if (count($pair) === 2) {
                $parts[$pair[0]] = $pair[1];
            }
        }

        return $parts;
    }
}
