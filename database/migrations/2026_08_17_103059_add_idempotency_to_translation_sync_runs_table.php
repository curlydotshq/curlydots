<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('translation_sync_runs', function (Blueprint $table) {
            $table->string('idempotency_key')->nullable()->after('project_id');
            $table->char('request_hash', 64)->nullable()->after('idempotency_key');

            $table->unique(
                ['project_id', 'idempotency_key'],
                'translation_sync_runs_project_id_idempotency_key_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('translation_sync_runs', function (Blueprint $table) {
            $table->dropUnique('translation_sync_runs_project_id_idempotency_key_unique');
            $table->dropColumn(['idempotency_key', 'request_hash']);
        });
    }
};
