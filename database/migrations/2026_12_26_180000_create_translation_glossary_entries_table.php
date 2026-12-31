<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('translation_glossary_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('source_language', 191);
            $table->string('target_language', 191);
            $table->string('term');
            $table->char('term_hash', 40);
            $table->json('senses')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'source_language', 'target_language', 'term_hash'], 'translation_glossary_entries_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_glossary_entries');
    }
};
