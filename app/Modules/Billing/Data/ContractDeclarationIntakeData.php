<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Models\BillingContractDeclaration;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the public form learns after sending: that the declaration arrived and
 * when, never whether or which contract it matched.
 */
#[TypeScript]
class ContractDeclarationIntakeData extends Data
{
    public function __construct(
        public string $type,
        public string $received_at,
        public bool $receipt_sent,
    ) {}

    public static function fromModel(BillingContractDeclaration $declaration): self
    {
        return new self(
            type: $declaration->type->value,
            received_at: $declaration->created_at->toIso8601String(),
            receipt_sent: $declaration->receipt_sent_at !== null,
        );
    }
}
