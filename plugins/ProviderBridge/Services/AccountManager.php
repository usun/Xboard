<?php

namespace Plugin\ProviderBridge\Services;

use App\Models\User;
use Plugin\ProviderBridge\Models\ExtProvider;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Plugin\ProviderBridge\Providers\Vox\VoxClient;

/**
 * 上游账号生命周期管理：绑定维护、创建、暂停、恢复。
 *
 * 幂等保障（三层）：
 * 1. external_id 确定性生成：xboard-u{user_id}
 * 2. 上游 createUser 幂等（已存在返回 created=false）
 * 3. ext_user_bindings 的 (provider_id, xboard_user_id) 唯一约束
 */
class AccountManager
{
    public function __construct(
        private readonly VoxClient $client,
        private readonly ExtProvider $provider,
    ) {
    }

    /**
     * 确定性 external_id：同一 Xboard 用户永远映射到同一 Vox 用户。
     */
    public function externalId(User $user): string
    {
        return 'xboard-u' . $user->id;
    }

    /**
     * 确保绑定存在；不存在时创建上游用户并落库。
     *
     * 注意：不设置 traffic_limit_gb（Vox 按 UTC 月重置，与 Xboard 账期不一致，
     * 精确限额由阶段 7 流量账本按账期计算）。
     */
    public function ensureBinding(User $user): ExtUserBinding
    {
        $binding = $this->findBinding($user);

        if ($binding) {
            return $binding;
        }

        $externalId = $this->externalId($user);
        $result = $this->client->createUser([
            'external_id' => $externalId,
            'label' => 'xboard-user-' . $user->id,
        ]);

        return ExtUserBinding::query()->create([
            'provider_id' => $this->provider->id,
            'xboard_user_id' => $user->id,
            'external_id' => $externalId,
            'vox_user_id' => $result['user']->id,
            'status' => $result['user']->status,
            'last_synced_at' => now(),
        ]);
    }

    /**
     * 确保权益生效：绑定恢复 active；若此前被暂停则恢复上游用户。
     *
     * @return string 实际动作：active / resumed
     */
    public function ensureEntitlement(ExtUserBinding $binding): string
    {
        if ($binding->status === ExtUserBinding::STATUS_ACTIVE) {
            $binding->forceFill(['last_synced_at' => now()])->save();
            return 'active';
        }

        $user = $this->client->resumeUser($binding->external_id);
        $binding->forceFill([
            'status' => $user->status,
            'last_synced_at' => now(),
        ])->save();

        return 'resumed';
    }

    /**
     * 暂停权益：上游 suspend + 绑定置为 suspended。
     * suspend 可安全重试（上游幂等），数秒内断开并停止计费。
     *
     * @return string 实际动作：suspended
     */
    public function suspendEntitlement(ExtUserBinding $binding): string
    {
        $user = $this->client->suspendUser($binding->external_id);
        $binding->forceFill([
            'status' => $user->status,
            'last_synced_at' => now(),
        ])->save();

        return 'suspended';
    }

    public function findBinding(User $user): ?ExtUserBinding
    {
        return ExtUserBinding::query()
            ->where('provider_id', $this->provider->id)
            ->where('xboard_user_id', $user->id)
            ->first();
    }
}
