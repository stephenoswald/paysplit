<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('split_allocations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('split_execution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('split_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('wallet_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('beneficiary_id')->nullable()->constrained()->nullOnDelete();
            $table->string('destination_type', 20);
            $table->string('destination_name_snapshot', 120);
            $table->json('destination_snapshot')->nullable();
            $table->string('allocation_type', 20);
            $table->unsignedBigInteger('configured_amount_minor')->nullable();
            $table->unsignedSmallInteger('configured_percentage_basis_points')->nullable();
            $table->unsignedSmallInteger('priority');
            $table->unsignedBigInteger('requested_amount_minor');
            $table->unsignedBigInteger('available_amount_minor');
            $table->unsignedBigInteger('allocated_amount_minor')->default(0);
            $table->string('status', 20);
            $table->string('skip_reason', 40)->nullable();
            $table->timestamps();

            $table->unique(['split_execution_id', 'split_rule_id'], 'split_allocations_execution_rule_uq');
            $table->index(['split_execution_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('split_allocations');
    }
};
