<?php

namespace App\Modules\Billing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class BillingCreditTopUpData extends Data
{
    /**
     * A top-up we offer: the US cents to order, and the credit they add.
     */
    public function __construct(
        public int $net_cents,
        public int $credit_usd_micros,
    ) {}
}
