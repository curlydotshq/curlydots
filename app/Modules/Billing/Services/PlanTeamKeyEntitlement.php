<?php

namespace App\Modules\Billing\Services;

use App\Models\Team;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\Billing\Enums\TeamPlan;

/**
 * On the hosted version a team may use its own AI provider key only on the Cloud
 * plan and without a failed payment. A failed renewal pauses the key at once, like
 * AI work on the platform's key, although the plan itself lasts through the grace
 * period. Without billing (self-hosted) every team may.
 */
class PlanTeamKeyEntitlement implements TeamKeyEntitlement
{
    public function __construct(private readonly TeamBilling $billing) {}

    public function allows(Team $team): bool
    {
        if (! $this->billing->enabled()) {
            return true;
        }

        return $this->billing->plan($team) === TeamPlan::Cloud && ! $this->billing->hasFailedPayment($team);
    }
}
