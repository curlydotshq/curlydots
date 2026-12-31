<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_refund_totals', function (Blueprint $table): void {
            $table->string('payment_intent')->primary();
            $table->unsignedBigInteger('charged_cents')->default(0);
            $table->unsignedBigInteger('refunded_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_refund_totals');
    }
};
