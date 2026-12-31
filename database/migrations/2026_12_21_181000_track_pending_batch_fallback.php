<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table): void {
            $table->boolean('fallback_pending')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table): void {
            $table->dropIndex(['fallback_pending']);
            $table->dropColumn('fallback_pending');
        });
    }
};
