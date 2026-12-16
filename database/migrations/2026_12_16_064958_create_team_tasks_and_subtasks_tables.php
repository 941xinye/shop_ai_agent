<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('team_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('task_no')->unique();
            $table->string('message_id')->unique();
            $table->string('session_id');
            $table->string('chat_id');
            $table->string('requester_id');
            $table->string('store_name');
            $table->string('sku');
            $table->string('locale');
            $table->text('reviews');
            $table->string('status')->default('pending');
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
        Schema::create('team_subtasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('team_tasks')->cascadeOnDelete();
            $table->string('agent');
            $table->string('status')->default('pending');
            $table->json('output_json')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unique(['task_id', 'agent']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_subtasks');
        Schema::dropIfExists('team_tasks');
    }
};
