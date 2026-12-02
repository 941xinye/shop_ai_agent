<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_messages', function (Blueprint $table) {
            $table->id();
            $table->string('session_id', 64);
            $table->string('role', 20);
            $table->longText('content')->nullable();
            // 模型返回的 tool_calls 必须原样保存，否则回放历史时 assistant 消息会缺少工具调用信息
            $table->json('tool_calls')->nullable();
            $table->string('tool_call_id', 100)->nullable();
            $table->unsignedInteger('step_order');
            $table->timestamps();

            // 按会话顺序读取消息是最主要的查询路径
            $table->index(['session_id', 'step_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_messages');
    }
};
