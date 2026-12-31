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
        Schema::table('ai_translation_batches', function (Blueprint $table) {
            $table->string('credential_version', 26)->nullable()->after('credential_source');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_translation_batches', function (Blueprint $table) {
            $table->dropColumn('credential_version');
        });
    }
};
