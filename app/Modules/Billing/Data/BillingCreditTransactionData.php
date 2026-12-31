<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Models\CreditTransaction;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class BillingCreditTransactionData extends Data
{
    public function __construct(
        public string $type,
        public int $amount_usd_micros,
        public ?int $paid_cents,
        public ?string $paid_currency,
        public string $created_at,
        public ?string $expires_at,
    ) {}

    public static function fromModel(CreditTransaction $transaction): self
    {
        return new self(
            type: $transaction->type->value,
            amount_usd_micros: $transaction->amount_usd_micros,
            paid_cents: $transaction->paid_cents,
            paid_currency: $transaction->paid_currency,
            created_at: $transaction->created_at->toIso8601String(),
            expires_at: $transaction->expires_at?->toIso8601String(),
        );
    }
}
