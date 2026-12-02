<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Vox 按日流量明细（ext_traffic_records）。
 */
class ExtTrafficRecord extends Model
{
    protected $table = 'ext_traffic_records';

    protected $guarded = [];

    protected $casts = [
        'traffic_date' => 'date',
        'up_bytes' => 'integer',
        'down_bytes' => 'integer',
        'total_bytes' => 'integer',
        'locations' => 'array',
    ];

    public $timestamps = true;
}
