<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_webhook_logs', function (Blueprint $table) {
            $table->char('route_hash', 64)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->index(['processed', 'dispatched_at']);
        });
        Schema::create('store_notifications', function (Blueprint $table) {
            $table->id();
            $table->char('dedupe_key', 64)->unique();
            $table->char('route_hash', 64);
            $table->string('store_name', 32);
            $table->date('report_day');
            $table->string('kind', 24);
            $table->string('currency', 3)->nullable();
            $table->string('amount', 40)->nullable();
            $table->text('content');
            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('first_attempt_at')->nullable();
            $table->timestamp('available_at');
            $table->timestamp('dispatched_at')->nullable();
            $table->string('message_id')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->index(['route_hash', 'report_day']);
            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_notifications');
        Schema::table('store_webhook_logs', function (Blueprint $table) {
            $table->dropIndex(['processed', 'dispatched_at']);
            $table->dropColumn(['route_hash', 'dispatched_at']);
        });
    }
};
