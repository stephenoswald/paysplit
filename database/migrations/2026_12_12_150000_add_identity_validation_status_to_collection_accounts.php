<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_accounts', function (Blueprint $table): void {
            $table->string('identity_validation_status', 30)->default('not_started')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('collection_accounts', function (Blueprint $table): void {
            $table->dropColumn('identity_validation_status');
        });
    }
};
