<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_transactions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('source_type', 50);
            $table->unsignedBigInteger('source_id');
            $table->string('reference', 120)->unique();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor_units');
            $table->string('description', 180);
            $table->string('status', 20)->default('posted');
            $table->timestamp('posted_at');
            $table->timestamps();

            $table->unique(['source_type', 'source_id'], 'ledger_transactions_source_uq');
            $table->index(['status', 'posted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_transactions');
    }
};
