<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExtUserBinding extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_DELETED = 'deleted';

    protected $table = 'ext_user_bindings';

    protected $guarded = [];

    public $timestamps = true;

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ExtProvider::class, 'provider_id');
    }
}
