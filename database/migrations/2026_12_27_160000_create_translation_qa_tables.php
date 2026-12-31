<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('translation_values', function (Blueprint $table): void {
            // The source value this translation was last checked against, null until its first check.
            $table->unsignedBigInteger('qa_source_value_id')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('translation_qa_emails')->default(true);
            $table->timestamp('translation_qa_emails_enabled_at')->nullable();
            $table->timestamp('translation_qa_emailed_at')->nullable();
        });

        Schema::create('translation_qa_findings', function (Blueprint $table): void {
            $table->id();
            $table->char('public_id', 36)->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('translation_key_id')->constrained()->cascadeOnDelete();
            $table->string('language_code');
            $table->foreignId('source_value_id')->constrained('translation_values')->cascadeOnDelete();
            $table->foreignId('target_value_id')->constrained('translation_values')->cascadeOnDelete();
            $table->char('fingerprint', 40);
            $table->string('check_type', 32);
            $table->string('severity', 16);
            $table->string('confidence', 16);
            $table->boolean('repairable');
            $table->text('expected')->nullable();
            $table->text('actual')->nullable();
            $table->boolean('is_notifiable');
            $table->timestamp('repair_attempted_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->foreignId('dismissed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('dismissed_source_value_id')->nullable();
            $table->unsignedBigInteger('dismissed_target_value_id')->nullable();
            $table->timestamps();

            $table->unique(['translation_key_id', 'language_code', 'fingerprint'], 'translation_qa_findings_discrepancy_unique');
            $table->index(['project_id', 'severity']);
            $table->index(['is_notifiable', 'created_at']);
        });

        Schema::create('translation_qa_notices', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('translation_qa_finding_id')->constrained()->cascadeOnDelete();

            $table->primary(['user_id', 'translation_qa_finding_id']);
        });

        Schema::create('translation_repairs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('translation_key_id')->constrained()->cascadeOnDelete();
            $table->string('language_code');
            $table->string('source_language');
            $table->unsignedBigInteger('source_value_id');
            $table->char('source_context_hash', 40)->nullable();
            $table->unsignedBigInteger('answered_question_id')->nullable();
            $table->unsignedInteger('target_version');
            $table->text('candidate');
            $table->json('question')->nullable();
            $table->string('processing_mode', 16);
            $table->string('spend_key')->unique();
            $table->timestamp('requested_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['translation_key_id', 'language_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_repairs');
        Schema::dropIfExists('translation_qa_notices');
        Schema::dropIfExists('translation_qa_findings');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['translation_qa_emails', 'translation_qa_emails_enabled_at', 'translation_qa_emailed_at']);
        });

        Schema::table('translation_values', function (Blueprint $table): void {
            $table->dropColumn('qa_source_value_id');
        });
    }
};
