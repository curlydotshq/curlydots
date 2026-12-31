<?php

namespace App\Modules\Billing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class BillingOverviewData extends Data
{
    /** @var array<int, BillingCreditTopUpData> */
    public array $credit_top_ups;

    /** @var array<int, BillingCreditTransactionData> */
    public array $credit_transactions;

    /** @var array<int, BillingContractData> */
    public array $contracts;

    /**
     * @param  array<int, BillingCreditTopUpData>  $credit_top_ups
     * @param  array<int, BillingCreditTransactionData>  $credit_transactions
     * @param  array<int, BillingContractData>  $contracts
     */
    public function __construct(
        public string $plan,
        public ?string $subscription_status,
        public ?string $subscription_ends_at,
        public bool $subscription_cancelled,
        public bool $payment_failed,
        public ?string $payment_failed_downgrade_at,
        public bool $ai_paused,
        public ?string $ai_paused_reason,
        public bool $credit_low,
        public bool $ai_requests_running,
        public bool $can_manage,
        public bool $has_billing_account,
        public ?string $billing_company_name,
        public ?string $billing_vat_id,
        public ?string $billing_country,
        public int $source_keys_used,
        public ?int $source_key_limit,
        public int $free_source_key_limit,
        public int $credit_balance_usd_micros,
        public int $free_credit_usd_micros,
        public ?string $free_credit_expires_at,
        public int $purchased_credit_usd_micros,
        public int $starter_credit_usd_micros,
        public int $starter_credit_valid_days,
        public int $ai_markup_percent,
        public ?string $plan_interval,
        public string $currency,
        public string $credit_currency,
        public int $credit_price_cents_per_10000_usd,
        public int $cloud_monthly_price_cents,
        public int $cloud_yearly_price_cents,
        public string $terms_version,
        public string $terms_url,
        public string $privacy_url,
        public string $withdrawal_notice_url,
        public string $terms_url_de,
        public string $privacy_url_de,
        public string $withdrawal_notice_url_de,
        public int $credit_min_cents,
        public int $credit_max_cents,
        public int $withdrawal_days,
        public string $early_start_consent,
        public string $early_start_consent_de,
        public ?string $plan_contract_number,
        public string $support_email,
        public string $support_phone,
        array $credit_top_ups,
        array $credit_transactions,
        array $contracts,
    ) {
        $this->credit_top_ups = $credit_top_ups;
        $this->credit_transactions = $credit_transactions;
        $this->contracts = $contracts;
    }
}
