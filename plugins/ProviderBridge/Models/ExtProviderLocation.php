<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;

class ExtProviderLocation extends Model
{
    protected $table = 'ext_provider_locations';

    protected $guarded = [];

    protected $casts = [
        'protocols' => 'array',
    ];

    public $timestamps = true;
}
