<?php

namespace App\Modules\Billing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Who a team's invoices are made out to and how its plan is paid. The company is null
 * for consumers, whose invoices carry the name alone.
 */
#[TypeScript]
class BillingDetailsData extends Data
{
    public function __construct(
        public ?string $company_name,
        public ?string $vat_id,
        public string $invoice_name,
        public ?string $email,
        public ?string $address,
        public ?string $country,
        public ?BillingPaymentMethodData $payment_method,
    ) {}
}
