<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtProvidersTable extends Migration
{
    /**
     * 供应商配置表：保存上游供应商（Vox）的连接信息与状态。
     */
    public function up(): void
    {
        Schema::create('ext_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->comment('供应商名称');
            $table->string('code')->unique()->comment('供应商代码，如 vox');
            $table->string('base_url')->comment('API 根地址');
            $table->text('api_key')->nullable()->comment('API Key，写入前加密');
            $table->string('status')->default('active')->comment('active/inactive');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_providers');
    }
}
