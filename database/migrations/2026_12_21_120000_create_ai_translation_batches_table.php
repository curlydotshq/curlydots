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
        Schema::create('ai_translation_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 32);
            $table->string('model', 100);
            $table->string('credential_source', 16);
            $table->string('source_language', 32);
            $table->string('target_language', 32);
            $table->string('provider_batch_id')->nullable();
            $table->string('status', 16);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'updated_at']);
        });

        Schema::create('ai_translation_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_translation_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('translation_key_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('source_value_id')->nullable();
            $table->char('source_context_hash', 40)->nullable();
            $table->unsignedInteger('target_version')->default(0);
            $table->string('status', 16);
            $table->timestamps();

            $table->index(['translation_key_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_translation_batch_items');
        Schema::dropIfExists('ai_translation_batches');
    }
};
