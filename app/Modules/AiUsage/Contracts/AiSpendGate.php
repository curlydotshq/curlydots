<?php

namespace App\Modules\AiUsage\Contracts;

use App\Models\Team;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Models\AiUsageRecord;

/**
 * Decides whether a team may spend on AI work paid for with the platform's provider
 * key. canSpend is a cheap check before building prompts: whether the team has credit
 * at all, held or not. reserve holds what a request is expected to cost before it is
 * sent, so parallel jobs cannot spend the same credit. Billing binds the implementation.
 *
 * Every request on the platform's key is reserved before it is sent, then settled
 * right after its ledger row is written, or released when it is not sent, is
 * rate-limited, cancelled or falls back to another request. Requests on a team's
 * own key are never held or debited.
 */
interface AiSpendGate
{
    public function canSpend(Team $team): bool;

    /**
     * Holds the request's expected billed amount, or, for a standard translation, all
     * credit that is left when that is less and no other request holds any. Idempotent per key: a key still
     * held for the same team stays Held, a settled key is AlreadySettled, and a
     * released key is held again when the credit covers it, so a queue retry can
     * reuse the key of a failed attempt. Any other answer holds nothing. A hold counts until
     * it is settled or released, also after expires_at, which only marks it overdue.
     */
    public function reserve(AiSpendRequest $request): AiSpendReservation;

    /**
     * Ends the hold once the request's usage record is written and charges the
     * record's exact billed amount, also when that is more than was held. Unknown, settled and released keys are
     * ignored.
     */
    public function settle(string $key, AiUsageRecord $record): void;

    /**
     * Frees the hold of a request that will not be billed. A settled key stays settled.
     */
    public function release(string $key): void;
}
