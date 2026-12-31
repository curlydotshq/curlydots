<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table): void {
            $table->timestamp('job_started_at')->nullable()->after('target_language');
        });
    }

    public function down(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table): void {
            $table->dropColumn('job_started_at');
        });
    }
};
