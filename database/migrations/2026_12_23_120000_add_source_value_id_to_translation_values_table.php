<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('translation_values', function (Blueprint $table) {
            $table->foreignId('source_value_id')->nullable()->constrained('translation_values')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('translation_values', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_value_id');
        });
    }
};
