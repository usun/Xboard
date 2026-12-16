<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;

/** 采样状态独立于限额调整结果；失败时保留最后一次成功的用量和账期。 */
class ExtTrafficSyncState extends Model
{
    protected $table = 'ext_traffic_sync_states';

    protected $guarded = [];

    protected $casts = [
        'attempted_at' => 'datetime',
        'succeeded_at' => 'datetime',
        'vox_used_bytes' => 'integer',
        'vox_month_used_bytes' => 'integer',
        'cycle_started_at' => 'integer',
        'cycle_ends_at' => 'integer',
        'cycle_fallback_to_month' => 'boolean',
    ];
}
