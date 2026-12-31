<?php

namespace App\Modules\Billing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Whether the signed-in user can still get the starter credit by confirming their email
 * address, creating their first team, or both.
 */
#[TypeScript]
class StarterCreditStatusData extends Data
{
    public function __construct(
        public bool $available,
        public bool $email_verified,
        /** The team that gets the credit, or null while the user has none. */
        public ?string $team_slug,
        public int $amount_usd_micros,
        public int $valid_days,
    ) {}
}
