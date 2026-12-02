<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddWebhookSecretToExtProvidersTable extends Migration
{
    /**
     * Webhook 验签密钥：必须加密存储（ExtProvider 的 encrypted cast），
     * 不写入插件 config.json（config.json 以明文存于 v2_plugin.config）。
     */
    public function up(): void
    {
        Schema::table('ext_providers', function (Blueprint $table) {
            $table->text('webhook_secret')->nullable()->after('api_key')->comment('HMAC 验签密钥，加密存储');
        });
    }

    public function down(): void
    {
        Schema::table('ext_providers', function (Blueprint $table) {
            $table->dropColumn('webhook_secret');
        });
    }
}
