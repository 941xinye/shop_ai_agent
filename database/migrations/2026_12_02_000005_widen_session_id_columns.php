<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 飞书会话 ID 形如 feishu_{chat_id}_{open_id}，两个 ID 各约 35 字符，
 * 拼起来会超过原来 64 的长度限制，这里统一放宽到 128。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->string('session_id', 128)->change();
        });

        Schema::table('agent_messages', function (Blueprint $table) {
            $table->string('session_id', 128)->change();
        });

        Schema::table('tool_calls_log', function (Blueprint $table) {
            $table->string('session_id', 128)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table) {
            $table->string('session_id', 64)->change();
        });

        Schema::table('agent_messages', function (Blueprint $table) {
            $table->string('session_id', 64)->change();
        });

        Schema::table('tool_calls_log', function (Blueprint $table) {
            $table->string('session_id', 64)->nullable()->change();
        });
    }
};
