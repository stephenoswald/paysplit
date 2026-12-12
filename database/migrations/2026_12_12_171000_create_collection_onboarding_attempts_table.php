<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_onboarding_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('collection_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('idempotency_key', 100);
            $table->char('identity_payload_hash', 64);
            $table->string('status', 40)->default('pending_customer_creation');
            $table->unsignedBigInteger('provider_customer_id')->nullable();
            $table->string('provider_customer_code', 60)->nullable();
            $table->timestamp('identity_consent_at');
            $table->string('identity_notice_version', 40);
            $table->timestamp('identity_submission_started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key'], 'collection_onboarding_idempotency_uq');
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_onboarding_attempts');
    }
};
