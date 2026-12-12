<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->uuid('claim_token')->nullable()->unique();
            $table->timestamp('claimed_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->dropUnique(['claim_token']);
            $table->dropIndex(['claimed_at']);
            $table->dropColumn(['claim_token', 'claimed_at']);
        });
    }
};
