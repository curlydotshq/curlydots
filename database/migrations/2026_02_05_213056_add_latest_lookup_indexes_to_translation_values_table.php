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
        Schema::table('translation_values', function (Blueprint $table) {
            $table->index(
                ['translation_key_id', 'language_code', 'version'],
                'translation_values_key_language_version_index',
            );

            $table->index(
                ['language_code', 'translation_key_id', 'version'],
                'translation_values_language_key_version_index',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('translation_values', function (Blueprint $table) {
            $table->dropIndex('translation_values_key_language_version_index');
            $table->dropIndex('translation_values_language_key_version_index');
        });
    }
};
