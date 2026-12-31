<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('translation_sync_runs', function (Blueprint $table) {
            $table->string('pull_request_status', 32)->default('not_applicable')->after('pr_output_transformer');
            $table->index(['project_id', 'pull_request_status']);
        });

        DB::table('translation_sync_runs')
            ->whereNotNull('pull_request_url')
            ->update(['pull_request_status' => 'created']);

        // Teams can read failure reasons from now on, and older ones may name the model CurlyDots used.
        DB::table('translation_sync_runs')
            ->where(function (Builder $query): void {
                foreach (['openai', 'gpt-', 'anthropic', 'claude', 'gemini'] as $name) {
                    $query->orWhereRaw('LOWER(failure_reason) LIKE ?', ["%{$name}%"]);
                }
            })
            ->update(['failure_reason' => 'Translation batch failed.']);
    }

    public function down(): void
    {
        Schema::table('translation_sync_runs', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'pull_request_status']);
            $table->dropColumn('pull_request_status');
        });
    }
};
