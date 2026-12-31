<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_translation_outputs', function (Blueprint $table): void {
            $table->text('response')->nullable()->change();
            $table->unsignedBigInteger('source_value_id')->nullable()->after('spend_key');
            $table->string('source_context_hash', 40)->nullable()->after('source_value_id');
            $table->unsignedInteger('target_version')->default(0)->after('source_context_hash');
        });
    }

    public function down(): void
    {
        Schema::table('ai_translation_outputs', function (Blueprint $table): void {
            $table->dropColumn(['source_value_id', 'source_context_hash', 'target_version']);
            $table->text('response')->nullable(false)->change();
        });
    }
};
