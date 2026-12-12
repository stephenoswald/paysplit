<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('split_executions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('salary_payment_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('salary_amount_minor');
            $table->unsignedBigInteger('total_allocated_minor')->default(0);
            $table->unsignedBigInteger('remaining_minor');
            $table->string('status', 30);
            $table->json('rule_snapshot');
            $table->timestamp('executed_at');
            $table->timestamps();

            $table->index(['user_id', 'executed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('split_executions');
    }
};
