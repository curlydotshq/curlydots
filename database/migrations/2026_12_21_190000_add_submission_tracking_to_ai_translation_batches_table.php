<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table): void {
            $table->string('submission_token', 36)->nullable()->after('provider_batch_id');
            $table->timestamp('submission_started_at')->nullable()->after('submission_token');
        });
    }

    public function down(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table): void {
            $table->dropColumn(['submission_token', 'submission_started_at']);
        });
    }
};
