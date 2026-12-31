<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_exchange_rates', function (Blueprint $table): void {
            $table->dateTime('effective_at')->primary();
            $table->date('quote_date')->unique();
            $table->decimal('usd_per_eur', 14, 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_exchange_rates');
    }
};
