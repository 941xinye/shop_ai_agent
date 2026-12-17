<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('article_reviews', function (Blueprint $table) {
            $table->string('draft_slug', 64)->nullable()->unique();
            $table->string('remote_key', 64)->nullable()->unique();
            $table->timestamp('checked_at')->nullable();
            $table->index(['status', 'updated_at']);
        });
        Schema::create('article_review_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('team_tasks')->restrictOnDelete();
            $table->string('event', 48);
            $table->string('status', 24);
            $table->string('actor', 128);
            $table->string('digest', 64)->nullable();
            $table->unsignedBigInteger('post_id')->nullable();
            $table->timestamp('created_at');
            $table->index(['task_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('article_review_events');
        Schema::table('article_reviews', function (Blueprint $table) {
            $table->dropIndex(['status', 'updated_at']);
            $table->dropUnique(['draft_slug']);
            $table->dropUnique(['remote_key']);
            $table->dropColumn(['draft_slug', 'remote_key', 'checked_at']);
        });
    }
};
