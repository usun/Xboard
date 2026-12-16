<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 统一流量账本快照（ext_traffic_snapshots）。
 */
class ExtTrafficSnapshot extends Model
{
    public const ACTION_NOOP = 'noop';
    public const ACTION_LIMIT_UPDATED = 'limit_updated';
    public const ACTION_SUSPENDED_EXHAUSTED = 'suspended_exhausted';
    public const ACTION_EXHAUSTED = 'exhausted';

    protected $table = 'ext_traffic_snapshots';

    protected $guarded = [];

    protected $casts = [
        'quota_bytes' => 'integer',
        'self_used_bytes' => 'integer',
        'vox_used_bytes' => 'integer',
        'vox_month_used_bytes' => 'integer',
        'remaining_bytes' => 'integer',
        'vox_traffic_limit_gb' => 'float',
        'cycle_started_at' => 'datetime',
        'cycle_ends_at' => 'datetime',
        'sampled_at' => 'datetime',
    ];

    public $timestamps = true;

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class, 'xboard_user_id');
    }
}
