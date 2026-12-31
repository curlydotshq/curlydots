<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Models\BillingContract;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class BillingContractData extends Data
{
    public function __construct(
        public string $number,
        public string $kind,
        public ?string $billing_interval,
        public int $price_cents,
        public string $currency,
        public ?int $credit_usd_cents,
        public bool $is_business,
        public string $concluded_at,
        public ?string $withdrawal_ends_at,
        public ?string $cancelled_at,
        public ?string $withdrawn_at,
        public ?string $ends_at,
    ) {}

    public static function fromModel(BillingContract $contract): self
    {
        return new self(
            number: $contract->number,
            kind: $contract->kind->value,
            billing_interval: $contract->billing_interval?->value,
            price_cents: $contract->price_cents,
            currency: $contract->currency,
            credit_usd_cents: $contract->credit_usd_cents,
            is_business: $contract->is_business,
            concluded_at: (string) $contract->concluded_at?->toIso8601String(),
            withdrawal_ends_at: $contract->isConsumer() ? $contract->withdrawalPeriodEndsAt()?->toIso8601String() : null,
            cancelled_at: $contract->cancelled_at?->toIso8601String(),
            withdrawn_at: $contract->withdrawn_at?->toIso8601String(),
            ends_at: $contract->ends_at?->toIso8601String(),
        );
    }
}
