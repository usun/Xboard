<?php

namespace Plugin\ProviderBridge\Services;

use Illuminate\Database\QueryException;
use Plugin\ProviderBridge\Jobs\CheckVoxBilling;
use Plugin\ProviderBridge\Jobs\ProcessVoxWebhook;
use Plugin\ProviderBridge\Jobs\SyncLocations;
use Plugin\ProviderBridge\Jobs\SyncTraffic;
use Plugin\ProviderBridge\Jobs\SyncUserStatus;
use Plugin\ProviderBridge\Models\ExtWebhookEvent;
use Plugin\ProviderBridge\Models\ExtUserBinding;
use Throwable;

/**
 * Vox Webhook 入库与异步处理（PROJECT_SPEC 9.1）。
 *
 * 关键约束：
 * - 事件可能重复/乱序：按事件 ID 去重，处理时以 Xboard 当前状态为准
 * - 不在回调中无条件 resume 用户（Vox 月初自动恢复场景，PROJECT_SPEC 7.4）
 * - 验签在 Controller 完成，本服务只处理已验签事件
 */
class WebhookHandler
{
    private const USER_EVENTS = [
        'user.created',
        'user.updated',
        'user.suspended',
        'user.resumed',
        'user.traffic_limit_reached',
        'user.deleted',
    ];

    public function __construct(
        private readonly ProviderService $providerService,
    ) {
    }

    /**
     * 持久化事件（去重）并派发异步任务。
     *
     * @param array<string, mixed> $payload
     * @return array{event: ExtWebhookEvent, duplicate: bool}
     */
    public function receive(array $payload): array
    {
        $eventId = (string) ($payload['id'] ?? '');
        $type = (string) ($payload['type'] ?? '');

        if ($eventId === '' || $type === '') {
            throw new \InvalidArgumentException('Webhook payload 缺少 id 或 type');
        }

        $provider = $this->providerService->getVoxProvider();

        $existing = ExtWebhookEvent::query()
            ->where('provider_id', $provider->id)
            ->where('event_id', $eventId)
            ->first();

        if ($existing) {
            // 上次处理失败或长时间未处理（如同步队列驱动下异常）时允许重新派发
            if ($this->shouldRedispatch($existing)) {
                ProcessVoxWebhook::dispatch((int) $existing->id);
            }

            return ['event' => $existing, 'duplicate' => true];
        }

        try {
            $event = ExtWebhookEvent::query()->create([
                'provider_id' => $provider->id,
                'event_id' => $eventId,
                'event_type' => mb_substr($type, 0, 64),
                'status' => ExtWebhookEvent::STATUS_PENDING,
                'payload' => $payload,
                'received_at' => now(),
            ]);
        } catch (QueryException) {
            // 并发重复投递：唯一约束兜底
            $event = ExtWebhookEvent::query()
                ->where('provider_id', $provider->id)
                ->where('event_id', $eventId)
                ->first();

            if (!$event) {
                throw new \RuntimeException('Webhook 事件入库失败');
            }

            return ['event' => $event, 'duplicate' => true];
        }

        ProcessVoxWebhook::dispatch((int) $event->id);

        return ['event' => $event, 'duplicate' => false];
    }

    /**
     * 是否需要重新派发：失败的事件立即可重试；pending 超过 2 分钟视为丢失。
     */
    private function shouldRedispatch(ExtWebhookEvent $event): bool
    {
        if ($event->status === ExtWebhookEvent::STATUS_FAILED) {
            return true;
        }

        return $event->status === ExtWebhookEvent::STATUS_PENDING
            && $event->received_at !== null
            && $event->received_at->lt(now()->subMinutes(2));
    }

    /**
     * 处理单条事件（由队列任务调用，可重试）。
     */
    public function process(int $eventId): void
    {
        $event = ExtWebhookEvent::query()->find($eventId);

        if (!$event) {
            return;
        }

        if (in_array($event->status, [ExtWebhookEvent::STATUS_PROCESSED, ExtWebhookEvent::STATUS_IGNORED], true)) {
            return;
        }

        $event->forceFill([
            'status' => ExtWebhookEvent::STATUS_PROCESSING,
            'attempts' => ((int) $event->attempts) + 1,
        ])->save();

        try {
            $outcome = $this->dispatch($event);

            $event->forceFill([
                'status' => $outcome === 'ignored'
                    ? ExtWebhookEvent::STATUS_IGNORED
                    : ExtWebhookEvent::STATUS_PROCESSED,
                'error_code' => null,
                'error_message' => null,
                'processed_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $event->forceFill([
                'status' => ExtWebhookEvent::STATUS_FAILED,
                'error_code' => class_basename($e),
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ])->save();

            throw $e;
        }
    }

    /**
     * @return string processed / ignored
     */
    private function dispatch(ExtWebhookEvent $event): string
    {
        $type = (string) $event->event_type;

        // 余额与账户级事件：只做监控，不改变用户状态
        if (str_starts_with($type, 'partner.')) {
            CheckVoxBilling::dispatch();
            return 'processed';
        }

        if ($type === 'location.endpoint_changed') {
            SyncLocations::dispatch();
            return 'processed';
        }

        if (!in_array($type, self::USER_EVENTS, true)) {
            return 'ignored';
        }

        $payload = (array) ($event->payload ?? []);
        $data = (array) ($payload['data'] ?? []);
        $externalId = (string) ($data['user']['external_id'] ?? '');

        if ($externalId === '') {
            return 'ignored';
        }

        $binding = ExtUserBinding::query()
            ->where('provider_id', $event->provider_id)
            ->where('external_id', $externalId)
            ->first();

        if (!$binding) {
            return 'ignored';
        }

        if ($type === 'user.deleted') {
            $binding->forceFill([
                'status' => ExtUserBinding::STATUS_DELETED,
                'last_synced_at' => now(),
            ])->save();

            return 'processed';
        }

        $userId = (int) $binding->xboard_user_id;

        if ($type === 'user.suspended') {
            // 上游暂停原因可能是 partner/admin/traffic_limit/balance，
            // 一律先落库为暂停，绝不在事件回调中恢复。
            $reason = (string) ($data['user']['suspend_reason'] ?? '');

            $binding->forceFill([
                'status' => ExtUserBinding::STATUS_SUSPENDED,
                'last_synced_at' => now(),
            ])->save();

            if ($reason === 'traffic_limit') {
                SyncTraffic::dispatch($userId);
            }

            return 'processed';
        }

        if ($type === 'user.traffic_limit_reached') {
            $binding->forceFill([
                'status' => ExtUserBinding::STATUS_SUSPENDED,
                'last_synced_at' => now(),
            ])->save();

            // 重算共享额度：仅有剩余额度时才可能（通过提高限额）恢复
            SyncTraffic::dispatch($userId);

            return 'processed';
        }

        // created / updated / resumed：以 Xboard 当前权益重算，resumed 额外要求仍有剩余额度
        SyncUserStatus::dispatch($userId, $type === 'user.resumed');

        return 'processed';
    }
}
