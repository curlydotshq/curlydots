<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('translation_questions', function (Blueprint $table): void {
            $table->id();
            $table->char('public_id', 36)->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('term');
            $table->char('term_hash', 40);
            $table->text('question');
            $table->json('suggested_answers');
            $table->string('status', 16);
            $table->timestamp('grouped_at')->nullable();
            $table->text('answer')->nullable();
            $table->string('answered_via', 16)->nullable();
            $table->foreignId('answered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->string('undone_via', 16)->nullable();
            $table->foreignId('undone_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status', 'term_hash']);
            $table->index(['status', 'grouped_at']);
        });

        Schema::create('translation_question_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('translation_question_id')->constrained()->cascadeOnDelete();
            $table->foreignId('translation_key_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_value_id')->constrained('translation_values')->cascadeOnDelete();
            $table->json('language_codes');
            $table->unsignedTinyInteger('top_likelihood');
            $table->boolean('is_excluded')->default(false);
            $table->timestamps();

            $table->unique(['translation_key_id', 'source_value_id'], 'translation_question_keys_key_source_unique');
        });

        Schema::create('translation_question_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('spend_key')->unique();
            $table->json('question_ids');
            $table->timestamp('requested_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_translation_truncations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('translation_key_id')->constrained()->cascadeOnDelete();
            $table->string('language_code');
            $table->char('request_hash', 40);
            $table->unsignedTinyInteger('attempts');
            $table->timestamps();

            $table->unique(['translation_key_id', 'language_code'], 'ai_translation_truncations_key_language_unique');
        });

        Schema::table('translation_values', function (Blueprint $table): void {
            $table->unsignedBigInteger('answered_question_id')->nullable();
            $table->unsignedBigInteger('created_with_question_id')->nullable();
        });

        foreach (['ai_translation_batch_items', 'ai_translation_outputs'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger('answered_question_id')->nullable()->after('source_context_hash');
            });
        }

        Schema::table('ai_translation_outputs', function (Blueprint $table): void {
            $table->mediumText('response')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('ai_translation_outputs', function (Blueprint $table): void {
            $table->text('response')->nullable()->change();
        });

        foreach (['ai_translation_batch_items', 'ai_translation_outputs'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('answered_question_id');
            });
        }

        Schema::table('translation_values', function (Blueprint $table): void {
            $table->dropColumn(['answered_question_id', 'created_with_question_id']);
        });

        Schema::dropIfExists('ai_translation_truncations');
        Schema::dropIfExists('translation_question_runs');
        Schema::dropIfExists('translation_question_keys');
        Schema::dropIfExists('translation_questions');
    }
};
