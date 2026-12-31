<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_translation_batch_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_leader_id')->nullable()->after('ai_translation_batch_id');
            $table->index(['ai_translation_batch_id', 'request_leader_id'], 'ai_batch_items_batch_leader_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ai_translation_batch_items', function (Blueprint $table): void {
            $table->dropIndex('ai_batch_items_batch_leader_idx');
            $table->dropColumn('request_leader_id');
        });
    }
};
