<?php

namespace App\Modules\Billing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What cancelling the plan now would do.
 */
#[TypeScript]
class BillingCancellationPreviewData extends Data
{
    public function __construct(
        public string $ends_at,
        public int $refund_cents,
        public string $currency,
    ) {}
}
