<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI credit becomes a US dollar balance, the currency AI providers price in, so usage
 * needs no exchange rate. Nobody had bought credit before, so amounts are not converted.
 * A contract keeps the credit it buys, because its price can be in any currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_transactions', fn (Blueprint $table) => $table->renameColumn('amount_eur_micros', 'amount_usd_micros'));
        Schema::table('credit_holds', function (Blueprint $table): void {
            $table->renameColumn('amount_eur_micros', 'amount_usd_micros');
            $table->renameColumn('charged_eur_micros', 'charged_usd_micros');
        });
        Schema::table('credit_holds', fn (Blueprint $table) => $table->dropColumn(['usd_per_eur', 'rate_date']));
        Schema::table('ai_translation_batches', fn (Blueprint $table) => $table->dropColumn('job_started_at'));
        Schema::table('billing_contracts', fn (Blueprint $table) => $table->unsignedInteger('credit_usd_cents')->nullable());
        Schema::dropIfExists('usage_exchange_rates');
    }

    public function down(): void
    {
        Schema::create('usage_exchange_rates', function (Blueprint $table): void {
            $table->dateTime('effective_at')->primary();
            $table->date('quote_date')->unique();
            $table->decimal('usd_per_eur', 14, 6);
        });
        Schema::table('billing_contracts', fn (Blueprint $table) => $table->dropColumn('credit_usd_cents'));
        Schema::table('ai_translation_batches', fn (Blueprint $table) => $table->timestamp('job_started_at')->nullable());
        Schema::table('credit_holds', function (Blueprint $table): void {
            $table->renameColumn('amount_usd_micros', 'amount_eur_micros');
            $table->renameColumn('charged_usd_micros', 'charged_eur_micros');
            $table->decimal('usd_per_eur', 12, 6)->default(1);
            $table->date('rate_date')->nullable();
        });
        Schema::table('credit_transactions', fn (Blueprint $table) => $table->renameColumn('amount_usd_micros', 'amount_eur_micros'));
    }
};
