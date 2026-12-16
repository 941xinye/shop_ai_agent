<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_tasks', function (Blueprint $table) {
            $table->string('retry_of', 27)->nullable()->unique();
            $table->char('input_site_hash', 64)->nullable();
            $table->index(['requester_id', 'chat_id', 'id']);
        });
        Schema::create('team_model_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subtask_id')->constrained('team_subtasks')->cascadeOnDelete();
            $table->string('model');
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->string('estimated_usd', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_model_calls');
        Schema::table('team_tasks', function (Blueprint $table) {
            $table->dropUnique(['retry_of']);
            $table->dropIndex(['requester_id', 'chat_id', 'id']);
            $table->dropColumn(['retry_of', 'input_site_hash']);
        });
    }
};
