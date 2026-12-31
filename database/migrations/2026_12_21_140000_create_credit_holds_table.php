<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit held for AI requests on the platform's key between sending and billing,
 * one row per request or batch item, so parallel work cannot spend the same credit.
 * Each hold keeps the exchange rate of its AI job; once settled it links the usage
 * record and stores what it was charged in euros.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('credit_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('key', 191)->unique();
            $table->unsignedBigInteger('amount_eur_micros');
            $table->decimal('usd_per_eur', 12, 6);
            $table->date('rate_date');
            $table->string('status', 16);
            $table->timestamp('expires_at');
            $table->unsignedBigInteger('ai_usage_record_id')->nullable()->unique();
            $table->bigInteger('charged_eur_micros')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'status', 'expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('credit_holds');
    }
};
