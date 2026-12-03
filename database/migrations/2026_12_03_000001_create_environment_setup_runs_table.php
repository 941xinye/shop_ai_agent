<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environment_setup_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('session_id')->index();
            $table->string('user_id')->index();
            $table->string('chat_id');
            $table->string('message_id')->nullable();
            $table->string('environment', 20);
            $table->string('platform', 30);
            $table->string('status', 30)->index();
            $table->string('wizard_step', 30)->nullable();
            $table->json('parameters')->nullable();
            $table->text('plan_json')->nullable();
            $table->string('plan_hash', 64)->nullable();
            $table->string('confirmation_token_hash', 64)->nullable();
            $table->timestamp('confirmation_expires_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->text('credential_payload')->nullable();
            $table->timestamp('credential_expires_at')->nullable();
            $table->string('credential_form_token_hash', 64)->nullable();
            $table->timestamp('credential_form_expires_at')->nullable();
            $table->timestamp('credential_received_at')->nullable();
            $table->json('result')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('environment_setup_runs');
    }
};
