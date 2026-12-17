<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_order_events', function (Blueprint $table) {
            $table->id();
            $table->char('route_hash', 64);
            $table->date('report_day');
            $table->string('order_id', 24);
            $table->string('kind', 16);
            $table->string('reference', 24);
            $table->char('currency', 3)->nullable();
            $table->string('amount', 38)->nullable();
            $table->unique(['route_hash', 'order_id', 'kind', 'reference'], 'store_order_event_unique');
            $table->index(['route_hash', 'report_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_order_events');
    }
};
