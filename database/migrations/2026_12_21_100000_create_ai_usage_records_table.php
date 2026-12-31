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
        Schema::create('ai_usage_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('translation_key_id')->nullable()->constrained()->nullOnDelete();
            $table->string('language_code', 32)->nullable();
            $table->string('feature', 32);
            $table->string('provider', 32);
            $table->string('model', 100);
            $table->string('processing_mode', 16);
            $table->string('credential_source', 16);
            $table->string('status', 16);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('cached_input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('reasoning_tokens')->default(0);
            $table->unsignedBigInteger('list_price_usd_micros')->default(0);
            $table->unsignedBigInteger('provider_cost_usd_micros')->default(0);
            $table->unsignedBigInteger('billed_usd_micros')->default(0);
            $table->string('provider_request_id')->nullable();
            $table->string('error_code', 100)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'created_at']);
            $table->index(['provider', 'model', 'created_at']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_usage_records');
    }
};
