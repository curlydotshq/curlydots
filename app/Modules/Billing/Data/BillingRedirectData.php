<?php

namespace App\Modules\Billing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class BillingRedirectData extends Data
{
    public function __construct(
        public string $url,
    ) {}
}
