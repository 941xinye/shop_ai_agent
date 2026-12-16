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
        Schema::create('queue_worker_leases', function (Blueprint $table) {
            $table->id();
            $table->string('connection', 100);
            $table->unsignedBigInteger('job_id');
            $table->unsignedInteger('attempt');
            $table->string('host');
            $table->unsignedBigInteger('pid');
            $table->unsignedBigInteger('seen_at');
            $table->unsignedBigInteger('deadline')->index();
            $table->unique(['connection', 'job_id', 'attempt']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('queue_worker_leases');
    }
};
