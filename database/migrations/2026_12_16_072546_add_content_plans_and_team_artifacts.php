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
        Schema::table('team_tasks', function (Blueprint $table) {
            $table->json('plan_json')->nullable();
            $table->string('card_message_id')->nullable();
        });
        Schema::table('team_subtasks', function (Blueprint $table) {
            $table->unsignedSmallInteger('step_no')->nullable();
            $table->json('depends_on')->nullable();
            $table->unique(['task_id', 'step_no']);
        });
        DB::table('team_subtasks')->where('agent', 'voc')->update(['step_no' => 1, 'depends_on' => '[]']);
        DB::table('team_subtasks')->where('agent', 'geo')->update(['step_no' => 2, 'depends_on' => '[1]']);
        Schema::create('team_artifacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subtask_id')->constrained('team_subtasks')->cascadeOnDelete();
            $table->string('kind');
            $table->string('path')->unique();
            $table->json('meta_json');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_artifacts');
        Schema::table('team_subtasks', function (Blueprint $table) {
            $table->dropUnique(['task_id', 'step_no']);
            $table->dropColumn(['step_no', 'depends_on']);
        });
        Schema::table('team_tasks', fn (Blueprint $table) => $table->dropColumn(['plan_json', 'card_message_id']));
    }
};
