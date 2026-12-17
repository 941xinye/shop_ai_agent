<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_alert_cases', function (Blueprint $table) {
            $table->unsignedInteger('assignment_version')->default(0);
        });
        Schema::table('store_notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('case_id')->nullable();
            $table->unsignedInteger('assignment_version')->nullable();
        });
        Schema::create('store_alert_transfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('case_id')->index();
            $table->char('message_hash', 64)->unique();
            $table->string('actor', 128);
            $table->string('previous_owner', 128);
            $table->string('new_owner', 128);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_alert_transfers');
        Schema::table('store_notifications', fn (Blueprint $table) => $table->dropColumn(['case_id', 'assignment_version']));
        Schema::table('store_alert_cases', fn (Blueprint $table) => $table->dropColumn('assignment_version'));
    }
};
