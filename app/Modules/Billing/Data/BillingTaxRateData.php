<?php

namespace App\Modules\Billing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The tax Stripe adds for a consumer in a country. It is null where it depends on the
 * full address, and zero where Stripe collects none.
 */
#[TypeScript]
class BillingTaxRateData extends Data
{
    public function __construct(
        public string $country,
        public ?float $percent,
    ) {}
}
