<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('task_id')->constrained('team_tasks');
            $table->string('status', 32);
            $table->string('message_id')->nullable();
            $table->string('actor');
            $table->string('site_hash', 64);
            $table->longText('snapshot')->nullable();
            $table->string('applied_version', 64)->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });
        Schema::create('listing_review_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('review_id')->constrained('listing_reviews');
            $table->string('actor');
            $table->string('status', 32);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_review_events');
        Schema::dropIfExists('listing_reviews');
    }
};
