<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('translation_glossaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('source_language', 191);
            $table->string('target_language', 191);
            $table->json('terms');
            $table->json('pending_terms')->nullable();
            $table->unsignedInteger('requests')->default(0);
            $table->timestamp('retry_after')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'source_language', 'target_language'], 'translation_glossaries_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_glossaries');
    }
};
