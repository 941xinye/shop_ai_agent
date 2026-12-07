<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 一键仿站使用独立 run 表，与建站、环境搭建的状态机完全隔离。
        Schema::create('site_clone_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('session_id')->index();
            $table->string('user_id')->index();
            $table->string('chat_id');
            $table->string('message_id')->nullable();
            $table->string('environment', 20);
            $table->string('site_id')->nullable()->index();
            $table->text('source_url')->nullable();
            $table->string('status', 30)->index();
            $table->string('wizard_step', 30)->nullable();
            $table->json('parameters')->nullable();
            $table->json('result')->nullable();
            $table->string('plan_hash', 64)->nullable();
            $table->timestamp('confirmation_expires_at')->nullable();
            $table->text('artifact_path')->nullable();
            $table->timestamp('artifact_expires_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_clone_runs');
    }
};
