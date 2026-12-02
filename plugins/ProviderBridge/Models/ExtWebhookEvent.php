<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vox Webhook 事件（ext_webhook_events）。
 *
 * 唯一约束 (provider_id, event_id) 保证重复投递只处理一次。
 */
class ExtWebhookEvent extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_IGNORED = 'ignored';
    public const STATUS_FAILED = 'failed';

    protected $table = 'ext_webhook_events';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public $timestamps = true;

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ExtProvider::class, 'provider_id');
    }
}
