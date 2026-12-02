<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtProviderLocationsTable extends Migration
{
    /**
     * 从上游同步的地区/协议元数据表。
     * 不得存放用户私钥或用户配置。
     */
    public function up(): void
    {
        Schema::create('ext_provider_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('ext_providers')->cascadeOnDelete();
            $table->string('location_id', 64)->comment('Vox 节点 ID，如 hk、jp-tokyo-2');
            $table->string('label')->comment('显示名，如 Japan (Tokyo)');
            $table->string('country', 8)->comment('ISO 3166-1 alpha-2 国家代码');
            $table->string('country_name')->nullable();
            $table->string('city')->nullable();
            $table->string('continent', 32)->nullable();
            $table->json('protocols')->comment('该地区支持的协议');
            $table->boolean('sellable')->default(false)->comment('是否可售（管理员开关）');
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['provider_id', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_provider_locations');
    }
}
