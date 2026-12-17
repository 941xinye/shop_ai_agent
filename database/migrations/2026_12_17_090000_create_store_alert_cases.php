<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_alert_cases', function (Blueprint $table) {
            $table->id();
            $table->char('route_hash', 64);
            $table->string('store_name', 32);
            $table->date('report_day');
            $table->string('rule', 24);
            $table->text('details');
            $table->string('assignee', 128)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->text('result')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['route_hash', 'report_day', 'rule']);
            $table->index(['route_hash', 'resolved_at', 'report_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_alert_cases');
    }
};
