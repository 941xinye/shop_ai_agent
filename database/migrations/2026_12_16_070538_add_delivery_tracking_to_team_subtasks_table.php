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
        Schema::table('team_subtasks', function (Blueprint $table) {
            $table->uuid('run_token')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('notification_status', 16)->nullable();
            $table->unsignedInteger('notification_attempts')->default(0);
            $table->string('notification_error')->nullable();
            $table->timestamp('notification_at')->nullable();
            $table->index(['status', 'dispatched_at']);
            $table->index(['notification_status', 'notification_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('team_subtasks', function (Blueprint $table) {
            $table->dropIndex(['status', 'dispatched_at']);
            $table->dropIndex(['notification_status', 'notification_at']);
            $table->dropColumn(['run_token', 'dispatched_at', 'attempts', 'notification_status', 'notification_attempts', 'notification_error', 'notification_at']);
        });
    }
};
