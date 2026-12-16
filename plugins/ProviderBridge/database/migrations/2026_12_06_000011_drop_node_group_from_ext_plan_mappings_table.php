<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class DropNodeGroupFromExtPlanMappingsTable extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ext_plan_mappings', 'node_group')) {
            Schema::table('ext_plan_mappings', function (Blueprint $table) {
                $table->dropColumn('node_group');
            });
        }
    }

    public function down(): void
    {
        // 仅恢复旧结构；历史组名副本无法恢复，权限组仍以套餐表为准。
        if (!Schema::hasColumn('ext_plan_mappings', 'node_group')) {
            Schema::table('ext_plan_mappings', function (Blueprint $table) {
                $table->string('node_group')->nullable()->comment('已弃用的自有节点组标识');
            });
        }
    }
}
