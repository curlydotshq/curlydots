<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table): void {
            $table->uuid('logical_job_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table): void {
            $table->dropIndex(['logical_job_id']);
            $table->dropColumn('logical_job_id');
        });
    }
};
