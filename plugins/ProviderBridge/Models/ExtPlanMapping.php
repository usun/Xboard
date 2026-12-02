<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExtPlanMapping extends Model
{
    protected $table = 'ext_plan_mappings';

    protected $guarded = [];

    protected $casts = [
        'locations' => 'array',
        'protocols' => 'array',
        'enabled' => 'boolean',
    ];

    public $timestamps = true;

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ExtProvider::class, 'provider_id');
    }
}
