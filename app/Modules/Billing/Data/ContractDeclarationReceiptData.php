<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Models\BillingContractDeclaration;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ContractDeclarationReceiptData extends Data
{
    public function __construct(
        public string $type,
        public string $outcome,
        public ?string $contract_number,
        public ?string $cancellation_kind,
        public ?string $requested_effective_date,
        public string $received_at,
        public ?string $effective_at,
        public ?int $refund_due_cents,
        public ?int $refunded_cents,
        public ?string $refund_currency,
        public bool $receipt_sent,
    ) {}

    public static function fromModel(BillingContractDeclaration $declaration): self
    {
        return new self(
            type: $declaration->type->value,
            outcome: $declaration->outcome->value,
            contract_number: $declaration->contract_number,
            cancellation_kind: $declaration->cancellation_kind?->value,
            requested_effective_date: $declaration->requested_effective_date?->toDateString(),
            received_at: $declaration->created_at->toIso8601String(),
            effective_at: $declaration->effective_at?->toIso8601String(),
            refund_due_cents: $declaration->refund_due_cents,
            refunded_cents: $declaration->refunded_cents,
            refund_currency: $declaration->refund_currency,
            receipt_sent: $declaration->receipt_sent_at !== null,
        );
    }
}
