<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('split_rules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wallet_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('beneficiary_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('allocation_type', 20);
            $table->unsignedBigInteger('amount_minor_units')->nullable();
            $table->unsignedSmallInteger('percentage_basis_points')->nullable();
            $table->unsignedSmallInteger('priority')->default(1);
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['user_id', 'status', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('split_rules');
    }
};
