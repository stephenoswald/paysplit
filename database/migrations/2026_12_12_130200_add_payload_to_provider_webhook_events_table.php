<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_webhook_events', function (Blueprint $table): void {
            $table->longText('payload')->nullable();
            $table->text('processing_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('provider_webhook_events', function (Blueprint $table): void {
            $table->dropColumn(['payload', 'processing_error']);
        });
    }
};
