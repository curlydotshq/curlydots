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
        Schema::create('translation_values', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 36)->unique();
            $table->foreignId('translation_key_id')->constrained()->cascadeOnDelete();
            $table->string('language_code', 10);
            $table->text('translation_value');
            $table->boolean('is_ai_translation')->default(false);
            $table->integer('version')->default(0);
            $table->text('reasoning')->nullable();
            $table->timestamps();

            $table->unique(['translation_key_id', 'language_code', 'is_ai_translation', 'version'], 'translation_values_unique');
            $table->index('public_id');
            $table->index('translation_key_id');
            $table->index('language_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('translation_values');
    }
};
