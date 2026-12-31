<?php

namespace App\Modules\AiUsage\Services;

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Models\AiUsageRecord;

/**
 * Default for installations without billing, such as self-hosted ones: nothing is
 * limited or held.
 */
class UnrestrictedAiSpendGate implements AiSpendGate
{
    public function canSpend(Team $team): bool
    {
        return true;
    }

    public function reserve(AiSpendRequest $request): AiSpendReservation
    {
        return AiSpendReservation::Held;
    }

    public function settle(string $key, AiUsageRecord $record): void {}

    public function release(string $key): void {}
}
