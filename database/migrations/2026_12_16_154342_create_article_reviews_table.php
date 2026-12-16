<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('article_reviews', function (Blueprint $table) {
            $table->foreignId('task_id')->primary()->constrained('team_tasks')->restrictOnDelete();
            $table->string('digest', 64);
            $table->string('token_hash', 64);
            $table->timestamp('expires_at');
            $table->string('status');
            $table->unsignedBigInteger('post_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('article_reviews');
    }
};
