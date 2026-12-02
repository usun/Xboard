<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtPlanMappingsTable extends Migration
{
    /**
     * Xboard 套餐与上游资源（地区/协议/设备权益）映射表。
     */
    public function up(): void
    {
        Schema::create('ext_plan_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('ext_providers')->cascadeOnDelete();
            $table->unsignedBigInteger('plan_id')->comment('Xboard 套餐 ID（只读关联，不加外键）');
            $table->string('node_group')->nullable()->comment('自有节点组标识');
            $table->json('locations')->comment('授权的 Vox 地区 ID 列表');
            $table->json('protocols')->comment('授权协议列表：vless/wireguard/amneziawg');
            $table->unsignedTinyInteger('max_devices')->default(5)->comment('设备数上限');
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['plan_id', 'provider_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_plan_mappings');
    }
}
