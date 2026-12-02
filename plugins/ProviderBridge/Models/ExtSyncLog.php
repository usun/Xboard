<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;

class ExtSyncLog extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    protected $table = 'ext_sync_logs';

    protected $guarded = [];

    protected $casts = [
        'context' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public $timestamps = true;
}
