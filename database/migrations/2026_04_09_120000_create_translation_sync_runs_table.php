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
        Schema::create('translation_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 36)->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('source', 32);
            $table->string('status', 32);
            $table->unsignedInteger('pending_batch_jobs')->default(0);
            $table->unsignedInteger('imported_keys_count')->default(0);
            $table->unsignedInteger('changed_keys_count')->default(0);
            $table->unsignedInteger('queued_batches_count')->default(0);
            $table->string('automatic_pr_creation', 32)->default('never');
            $table->string('github_repository')->default('');
            $table->string('github_base_branch')->default('');
            $table->longText('pr_output_transformer')->nullable();
            $table->text('pull_request_url')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index('public_id');
            $table->index(['project_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('translation_sync_runs');
    }
};
