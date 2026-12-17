<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_notifications', function (Blueprint $table) {
            $table->unsignedInteger('zero_order_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('store_notifications', function (Blueprint $table) {
            $table->dropColumn('zero_order_days');
        });
    }
};
