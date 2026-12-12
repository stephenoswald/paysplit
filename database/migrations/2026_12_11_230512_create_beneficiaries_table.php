<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('beneficiaries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('category', 50);
            $table->string('bank_name', 120);
            $table->string('bank_code', 20)->nullable();
            $table->text('account_number');
            $table->char('account_number_last4', 4);
            $table->text('account_name')->nullable();
            $table->string('narration', 140)->nullable();
            $table->string('verification_status', 30)->default('not_verified');
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('beneficiaries');
    }
};
