<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_accounts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 40)->default('paystack');
            $table->unsignedBigInteger('provider_customer_id')->nullable();
            $table->string('provider_customer_code', 60);
            $table->string('provider_dedicated_account_id', 60)->nullable();
            $table->text('account_number')->nullable();
            $table->char('account_number_hash', 64)->nullable();
            $table->string('account_name', 150)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_slug', 60)->nullable();
            $table->char('currency', 3)->default('NGN');
            $table->string('status', 30)->default('pending');
            $table->timestamp('assigned_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_customer_code'], 'collection_accounts_provider_customer_code_uq');
            $table->unique(['provider', 'provider_dedicated_account_id'], 'collection_accounts_provider_dva_id_uq');
            $table->unique(['provider', 'account_number_hash'], 'collection_accounts_provider_account_hash_uq');
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_accounts');
    }
};
