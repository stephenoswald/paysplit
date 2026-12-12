<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_accounts', function (Blueprint $table): void {
            $table->string('identity_confirmation_source', 30)->nullable()->after('identity_validation_status');
            $table->timestamp('identity_confirmed_at')->nullable()->after('identity_confirmation_source');
            $table->timestamp('last_reconciled_at')->nullable()->after('identity_confirmed_at');
            $table->timestamp('assignment_started_at')->nullable()->after('last_reconciled_at');
            $table->timestamp('dva_verified_at')->nullable()->after('assignment_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('collection_accounts', function (Blueprint $table): void {
            $table->dropColumn([
                'identity_confirmation_source',
                'identity_confirmed_at',
                'last_reconciled_at',
                'assignment_started_at',
                'dva_verified_at',
            ]);
        });
    }
};
