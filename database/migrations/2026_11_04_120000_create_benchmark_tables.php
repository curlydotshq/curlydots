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
        Schema::create('benchmark_datasets', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('source_url', 2048)->nullable();
            $table->string('license', 191)->nullable();
            $table->text('provenance')->nullable();
            $table->string('starter_key', 120)->nullable();
            $table->json('changelog');
            $table->timestamps();

            $table->unique(['team_id', 'starter_key']);
            $table->index(['team_id', 'created_at']);
        });

        Schema::create('benchmark_cases', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('benchmark_dataset_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 191);
            $table->string('source_language', 16);
            $table->string('target_language', 16);
            $table->string('formality', 16)->nullable();
            $table->string('domain', 64);
            $table->string('split', 8);
            $table->text('source_text');
            $table->text('instructions')->nullable();
            $table->text('context')->nullable();
            $table->text('code_context')->nullable();
            $table->json('references');
            $table->json('metadata')->nullable();
            $table->unsignedInteger('added_in_version');
            $table->timestamps();

            $table->unique(['benchmark_dataset_id', 'external_id']);
            $table->index(['benchmark_dataset_id', 'split', 'source_language', 'target_language'], 'benchmark_cases_selection_index');
        });

        Schema::create('benchmark_pipelines', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->json('stages');
            $table->timestamps();

            $table->index(['team_id', 'created_at']);
        });

        Schema::create('benchmark_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('benchmark_dataset_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('benchmark_pipeline_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16);
            $table->string('split', 8);
            $table->string('direction', 8);
            $table->unsignedInteger('max_cases');
            $table->unsignedInteger('case_count');
            $table->unsignedInteger('dataset_version');
            $table->string('case_fingerprint', 64);
            $table->string('judge_fingerprint', 64);
            $table->json('dataset_snapshot');
            $table->json('pipeline_snapshot');
            $table->json('judge_snapshot');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'created_at']);
            $table->index(['team_id', 'status']);
        });

        Schema::create('benchmark_results', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('benchmark_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('benchmark_case_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('position');
            $table->string('direction', 8);
            $table->json('case_snapshot');
            $table->string('status', 16);
            $table->string('failure_stage', 16)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->text('final_translation')->nullable();
            $table->json('stage_outputs');
            $table->json('judge_output')->nullable();
            $table->string('auto_verdict', 16)->nullable();
            $table->json('auto_errors')->nullable();
            $table->unsignedInteger('pipeline_prompt_tokens')->nullable();
            $table->unsignedInteger('pipeline_completion_tokens')->nullable();
            $table->decimal('pipeline_cost', 14, 6)->nullable();
            $table->unsignedInteger('pipeline_latency_ms')->nullable();
            $table->unsignedInteger('judge_prompt_tokens')->nullable();
            $table->unsignedInteger('judge_completion_tokens')->nullable();
            $table->decimal('judge_cost', 14, 6)->nullable();
            $table->unsignedInteger('judge_latency_ms')->nullable();
            $table->json('human_reviews');
            $table->string('human_verdict', 16)->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['benchmark_run_id', 'position']);
            $table->index(['benchmark_run_id', 'status']);
            $table->index(['benchmark_run_id', 'direction']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('benchmark_results');
        Schema::dropIfExists('benchmark_runs');
        Schema::dropIfExists('benchmark_pipelines');
        Schema::dropIfExists('benchmark_cases');
        Schema::dropIfExists('benchmark_datasets');
    }
};
