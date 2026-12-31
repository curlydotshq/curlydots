<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosted_spend_controls', function (Blueprint $table): void {
            $table->string('provider', 32)->primary();
            $table->boolean('paused')->default(false);
        });
        DB::table('hosted_spend_controls')->insert([
            ['provider' => 'anthropic'], ['provider' => 'gemini'], ['provider' => 'openai'],
        ]);

        Schema::table('credit_holds', function (Blueprint $table): void {
            $table->string('provider', 32)->nullable();
            $table->unsignedBigInteger('max_cost_usd_micros')->nullable();
            $table->index(['status', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::table('credit_holds', function (Blueprint $table): void {
            $table->dropIndex(['status', 'provider']);
            $table->dropColumn(['provider', 'max_cost_usd_micros']);
        });
        Schema::dropIfExists('hosted_spend_controls');
    }
};
