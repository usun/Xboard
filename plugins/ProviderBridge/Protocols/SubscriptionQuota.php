<?php

namespace Plugin\ProviderBridge\Protocols;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Plugin\ProviderBridge\Services\TrafficReadService;

/**
 * 订阅流量口径适配。
 *
 * 各客户端只认识订阅头的 upload/download/total，剩余流量由客户端按
 * total - upload - download 自行计算。原生协议直接透出 Xboard 的 u/d 与
 * transfer_enable，不含 Vox 用量，因此订阅里看到的已用与剩余都偏小/偏大。
 *
 * 这里沿用用户端流量接口的同一口径（TrafficReadService::summary），在协议
 * 实例化之前折算到本次请求的用户属性：
 * - total 保持套餐额度 transfer_enable
 * - upload 保留原生上传量，共享差额并入 download
 * - 客户端算出的剩余等于 remaining_bytes
 *
 * 只改本次请求内的模型属性，不写库；账期未同步、无限额度或账本不可用时
 * 保持原生值，不伪造剩余。插件停用后订阅回到原生行为。
 */
final class SubscriptionQuota
{
    /** @var \WeakMap<object, array{summary: array|null, applied: bool}>|null */
    private static ?\WeakMap $state = null;

    /** 本次订阅请求的权威口径摘要；同一用户对象只查询一次。 */
    public static function summary(User $user): ?array
    {
        return self::state($user)['summary'];
    }

    /** 把共享已用量折算进用户属性，供原生与插件协议输出订阅信息。 */
    public static function apply(User $user): void
    {
        $state = self::state($user);
        if ($state['applied']) {
            return;
        }
        self::store($user, ['applied' => true]);

        if ($state['summary'] === null) {
            return;
        }

        $nativeDownload = (int) ($user->d ?? 0);
        $values = self::headerValues(
            $state['summary'],
            (int) ($user->u ?? 0),
            $nativeDownload,
            (int) ($user->transfer_enable ?? 0)
        );

        if ($values['download'] !== $nativeDownload) {
            $user->setAttribute('d', $values['download']);
        }
    }

    /**
     * 纯计算：按共享额度摘要折算订阅头三元组。
     *
     * @param array{available?:bool, unlimited?:bool, total_used_bytes?:int|null} $summary
     * @return array{upload:int, download:int, total:int}
     */
    public static function headerValues(array $summary, int $upload, int $download, int $total): array
    {
        $upload = max(0, $upload);
        $download = max(0, $download);
        $total = max(0, $total);

        $usable = $total > 0
            && ($summary['available'] ?? false)
            && !($summary['unlimited'] ?? false)
            && ($summary['total_used_bytes'] ?? null) !== null;

        if (!$usable) {
            return ['upload' => $upload, 'download' => $download, 'total' => $total];
        }

        // 原生自有用量理论上已被包含在 total_used_bytes 内，取较大值防止账本滞后。
        $used = max($upload + $download, (int) $summary['total_used_bytes']);
        // 超出额度时收敛到额度内，客户端剩余显示为 0 而不是负数。
        $download = $used >= $total ? max(0, $total - $upload) : $used - $upload;

        return ['upload' => $upload, 'download' => max(0, $download), 'total' => $total];
    }

    /** @return array{summary: array|null, applied: bool} */
    private static function state(User $user): array
    {
        self::$state ??= new \WeakMap();
        if (isset(self::$state[$user])) {
            return self::$state[$user];
        }

        $summary = null;
        try {
            $summary = app(TrafficReadService::class)->summary($user);
        } catch (\Throwable $e) {
            // 账本不可用时保持原生行为，订阅本身必须继续可用。
            Log::warning('ProviderBridge 订阅流量口径计算失败，已回退原生值', ['error_type' => get_class($e)]);
        }

        $state = ['summary' => $summary, 'applied' => false];
        self::$state[$user] = $state;

        return $state;
    }

    private static function store(User $user, array $patch): void
    {
        self::$state ??= new \WeakMap();
        self::$state[$user] = array_replace(self::state($user), $patch);
    }
}
