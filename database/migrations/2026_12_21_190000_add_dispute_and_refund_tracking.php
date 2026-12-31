<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_disputes', function (Blueprint $table): void {
            $table->id();
            $table->string('stripe_dispute_id')->unique();
            $table->string('payment_intent')->index();
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency', 3)->nullable();
            $table->string('status', 32);
            $table->timestamps();
        });

        Schema::create('billing_invoice_payments', function (Blueprint $table): void {
            $table->string('payment_intent')->primary();
            $table->string('stripe_subscription_id')->index();
            $table->string('stripe_invoice_id')->nullable();
            $table->timestamps();
        });

        Schema::table('billing_contract_declarations', function (Blueprint $table): void {
            $table->timestamp('failing_since')->nullable()->after('refund_status');
            $table->unsignedInteger('refunded_elsewhere_cents')->nullable()->after('refunded_cents');
        });
    }

    public function down(): void
    {
        Schema::table('billing_contract_declarations', function (Blueprint $table): void {
            $table->dropColumn(['failing_since', 'refunded_elsewhere_cents']);
        });
        Schema::dropIfExists('billing_invoice_payments');
        Schema::dropIfExists('billing_disputes');
    }
};
