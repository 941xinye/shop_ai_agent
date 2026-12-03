<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 一键建站与环境搭建分开记录，避免两套流程共用同一个状态机。
        Schema::create('site_build_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('session_id')->index();
            $table->string('user_id')->index();
            $table->string('chat_id');
            $table->string('message_id')->nullable();
            $table->string('environment', 20);
            $table->string('status', 30)->index();
            $table->string('wizard_step', 30)->nullable();
            $table->json('parameters')->nullable();
            $table->json('result')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_build_runs');
    }
};
