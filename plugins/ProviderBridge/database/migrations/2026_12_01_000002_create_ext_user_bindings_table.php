<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateExtUserBindingsTable extends Migration
{
    /**
     * Xboard 用户与上游（Vox）用户绑定表。
     */
    public function up(): void
    {
        Schema::create('ext_user_bindings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('ext_providers')->cascadeOnDelete();
            $table->unsignedBigInteger('xboard_user_id')->comment('Xboard 用户 ID（只读关联，不加外键）');
            $table->string('external_id', 80)->comment('Vox external_id，1-80 字符');
            $table->unsignedBigInteger('vox_user_id')->nullable()->comment('Vox 用户 ID（若上游返回）');
            $table->string('status', 32)->default('active')->comment('active/suspended/deleted');
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['provider_id', 'xboard_user_id']);
            $table->unique(['provider_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_user_bindings');
    }
}
