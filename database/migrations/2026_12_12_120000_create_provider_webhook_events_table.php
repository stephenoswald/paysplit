<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 40);
            $table->char('event_key', 64)->unique();
            $table->string('event_type', 120);
            $table->string('resource_reference', 120)->nullable()->index();
            $table->string('resource_id', 120)->nullable();
            $table->char('payload_hash', 64);
            $table->string('processing_status', 30)->default('received')->index();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_webhook_events');
    }
};
