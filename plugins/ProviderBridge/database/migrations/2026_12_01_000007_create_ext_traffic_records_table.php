<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtTrafficRecordsTable extends Migration
{
    /**
     * Vox 按日流量明细（UTC 自然日），用于把 Vox 用量映射到 Xboard 账期。
     * 只保存字节数与地区分布，不含用户凭证。
     */
    public function up(): void
    {
        // 卸载后保留账本表；重新安装时跳过重复建表。
        if (Schema::hasTable('ext_traffic_records')) {
            return;
        }

        Schema::create('ext_traffic_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('ext_providers')->cascadeOnDelete();
            $table->unsignedBigInteger('xboard_user_id')->comment('Xboard 用户 ID（只读关联）');
            $table->string('external_id', 80);
            $table->date('traffic_date')->comment('Vox 计量日期（UTC）');
            $table->unsignedBigInteger('up_bytes')->default(0);
            $table->unsignedBigInteger('down_bytes')->default(0);
            $table->unsignedBigInteger('total_bytes')->default(0);
            $table->json('locations')->nullable()->comment('按地区名称的流量分布');
            $table->timestamps();

            $table->unique(
                ['provider_id', 'xboard_user_id', 'traffic_date'],
                'ext_traffic_records_user_date_unique'
            );
            $table->index(['provider_id', 'traffic_date']);
        });
    }

    public function down(): void
    {
        // 历史用量是额度核算凭据，插件卸载不得删除；保留表与数据。
    }
}
