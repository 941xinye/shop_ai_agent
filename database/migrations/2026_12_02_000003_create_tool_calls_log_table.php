<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_calls_log', function (Blueprint $table) {
            $table->id();
            // Planner 没有会话概念，允许为空
            $table->string('session_id', 64)->nullable()->index();
            $table->string('tool_name', 100)->index();
            $table->json('args_json')->nullable();
            $table->json('result_json')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->boolean('success')->default(true);
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_calls_log');
    }
};
