<?php

namespace App\Modules\Billing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The payment method Stripe charges for the plan. Only cards have a brand, digits and expiry.
 */
#[TypeScript]
class BillingPaymentMethodData extends Data
{
    public function __construct(
        public string $type,
        public ?string $brand,
        public ?string $last4,
        public ?int $exp_month,
        public ?int $exp_year,
    ) {}
}
