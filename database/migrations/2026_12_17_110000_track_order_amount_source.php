<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_order_events', function (Blueprint $table) {
            $table->unsignedBigInteger('amount_log_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('store_order_events', fn (Blueprint $table) => $table->dropColumn('amount_log_id'));
    }
};
