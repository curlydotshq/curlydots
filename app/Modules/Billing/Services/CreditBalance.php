<?php

namespace App\Modules\Billing\Services;

use Illuminate\Support\Carbon;

/**
 * A team's AI credit split by kind, in US dollar micros. Free credit is used first and
 * lapses at its expiry; purchased credit never expires and is refundable.
 * Purchased credit goes negative when usage overshoots the balance.
 */
final readonly class CreditBalance
{
    public function __construct(
        public int $freeUsdMicros,
        public ?Carbon $freeExpiresAt,
        public int $purchasedUsdMicros,
    ) {}

    public function totalUsdMicros(): int
    {
        return $this->freeUsdMicros + $this->purchasedUsdMicros;
    }

    public function isLow(): bool
    {
        return $this->totalUsdMicros() < (int) config('billing.credits.low_balance_usd_micros');
    }
}
