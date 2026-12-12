<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table): void {
            $table->string('paystack_recipient_code', 60)->nullable()->unique();
            $table->timestamp('bank_account_verified_at')->nullable();
            $table->timestamp('recipient_created_at')->nullable();
        });

        Schema::create('payout_transfers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('beneficiary_id')->constrained()->restrictOnDelete();
            $table->char('beneficiary_account_hash', 64);
            $table->string('beneficiary_bank_code', 20);
            $table->string('idempotency_key', 100);
            $table->string('provider_reference', 50)->unique();
            $table->unsignedBigInteger('amount_minor_units');
            $table->char('currency', 3)->default('NGN');
            $table->string('status', 24)->default('pending');
            $table->string('provider_status', 32)->nullable();
            $table->string('provider_transfer_code', 60)->nullable()->unique();
            $table->string('provider_transfer_id', 80)->nullable()->unique();
            $table->string('recipient_code', 60)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('in_flight_posted_at')->nullable();
            $table->timestamp('provider_processed_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('failure_code', 100)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key'], 'payout_user_idempotency_uq');
            $table->index(['beneficiary_id', 'status']);
            $table->index(['status', 'processing_started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_transfers');

        Schema::table('beneficiaries', function (Blueprint $table): void {
            $table->dropUnique(['paystack_recipient_code']);
            $table->dropColumn([
                'paystack_recipient_code',
                'bank_account_verified_at',
                'recipient_created_at',
            ]);
        });
    }
};
