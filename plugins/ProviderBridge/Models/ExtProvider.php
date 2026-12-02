<?php

namespace Plugin\ProviderBridge\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 上游供应商配置表（ext_providers）。
 *
 * 注意：api_key 为敏感字段，写入前必须加密，不得明文入库或进入日志。
 */
class ExtProvider extends Model
{
    protected $table = 'ext_providers';

    protected $guarded = [];

    protected $casts = [
        // 敏感字段：Laravel encrypted cast，基于 APP_KEY 加密存储，读出时自动解密
        'api_key' => 'encrypted',
        'webhook_secret' => 'encrypted',
    ];

    public $timestamps = true;
}
