<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_payments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('collection_account_id')->constrained()->restrictOnDelete();
            $table->string('provider', 40)->default('paystack');
            $table->string('provider_transaction_id', 80);
            $table->string('provider_reference', 120);
            $table->unsignedBigInteger('amount_minor_units');
            $table->char('currency', 3);
            $table->string('status', 30)->default('confirmed');
            $table->string('channel', 50)->nullable();
            $table->char('provider_payload_hash', 64);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_transaction_id']);
            $table->unique(['provider', 'provider_reference']);
            $table->index(['user_id', 'status', 'paid_at']);
            $table->index(['collection_account_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_payments');
    }
};
