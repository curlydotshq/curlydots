<?php

namespace App\Modules\AiUsage\Contracts;

use App\Modules\AiUsage\Models\AiUsageRecord;

/**
 * Tells billing what became of the request behind a spend key whose hold outlived
 * its expiry, so the hold can be settled or released instead of blocking credit.
 */
interface AiSpendKeyLookup
{
    /**
     * Whether the request may still be sent or charged by the provider.
     */
    public function isInFlight(string $key): bool;

    /**
     * The usage row recorded for the request, when it is known.
     */
    public function usageRecord(string $key): ?AiUsageRecord;
}
