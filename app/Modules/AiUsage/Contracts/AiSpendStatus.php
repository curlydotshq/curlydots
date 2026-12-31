<?php

namespace App\Modules\AiUsage\Contracts;

use App\Models\Team;

/**
 * Why the spend gate stops a team, beyond its credit. canSpend() answers false for
 * every team during the hosted emergency pause and for a team whose plan payment
 * failed, so the pipeline asks this to tell the team the actual reason instead of
 * that its credit is used up. Polling and settling running work are not affected.
 */
interface AiSpendStatus
{
    /**
     * New AI work paid with the platform's key is switched off for everyone.
     */
    public function isPaused(): bool;

    /**
     * The team's plan payment failed; its AI work pauses until it is paid.
     */
    public function paymentFailed(Team $team): bool;
}
