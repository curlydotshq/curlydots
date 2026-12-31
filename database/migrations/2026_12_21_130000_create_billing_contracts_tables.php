<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every purchase is a contract with a number the buyer can quote, the buyer's
 * early-start consent, and its withdrawal or cancellation. Declarations keep each
 * withdrawal and cancellation as received, including those matching no contract,
 * with the refund owed and how far carrying it out got, so a failed step can be
 * resumed without paying twice. Both outlive the team, because they are evidence.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('billing_contracts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 16)->unique();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('buyer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('buyer_email');
            $table->string('locale', 8)->default('en');
            $table->string('kind', 16);
            $table->string('billing_interval', 16)->nullable();
            $table->unsignedInteger('price_cents');
            $table->string('currency', 3);
            $table->boolean('is_business');
            $table->string('company_name')->nullable();
            $table->string('vat_id', 32)->nullable();
            $table->timestamp('early_start_consented_at')->nullable();
            $table->string('terms_version', 32)->nullable();
            $table->char('terms_sha256', 64)->nullable();
            $table->string('stripe_checkout_session_id')->nullable()->unique();
            $table->string('stripe_subscription_id')->nullable()->index();
            $table->string('stripe_payment_intent_id')->nullable()->index();
            $table->timestamp('concluded_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('processing_declaration_id')->nullable();
            $table->timestamp('confirmation_sent_at')->nullable();
            $table->timestamp('disputed_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'concluded_at']);
        });

        Schema::create('billing_contract_declarations', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->foreignId('billing_contract_id')->nullable()->constrained()->nullOnDelete();
            $table->string('contract_number', 64)->nullable();
            $table->string('name');
            $table->string('email');
            $table->string('locale', 8)->default('en');
            $table->string('cancellation_kind', 16)->nullable();
            $table->text('reason')->nullable();
            $table->date('requested_effective_date')->nullable();
            $table->string('outcome', 32);
            $table->timestamp('authorized_at')->nullable();
            $table->string('authorized_by', 64)->nullable();
            $table->char('verification_token_hash', 64)->nullable();
            $table->timestamp('verification_sent_at')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->unsignedInteger('refund_due_cents')->nullable();
            $table->unsignedInteger('refunded_cents')->nullable();
            $table->string('refund_currency', 3)->nullable();
            $table->string('refund_payment_intent_id')->nullable();
            $table->string('stripe_refund_id')->nullable()->unique();
            $table->string('refund_status', 32)->nullable();
            $table->timestamp('subscription_settled_at')->nullable();
            $table->timestamp('receipt_sent_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['outcome', 'updated_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_contract_declarations');
        Schema::dropIfExists('billing_contracts');
    }
};
