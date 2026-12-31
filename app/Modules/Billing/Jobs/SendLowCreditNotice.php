<?php

namespace App\Modules\Billing\Jobs;

use App\Models\Team;
use App\Modules\Billing\Mail\LowCreditMail;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\TeamBilling;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/**
 * Emails the owner once that the AI credit runs out. Unique per team, because parallel
 * translations settle at the same time.
 */
class SendLowCreditNotice implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public function __construct(public int $teamId) {}

    public function uniqueId(): string
    {
        return (string) $this->teamId;
    }

    public function handle(CreditLedger $ledger, TeamBilling $billing): void
    {
        $team = Team::query()->find($this->teamId);
        $email = $team?->stripeEmail();
        if ($team === null || blank($email) || ! $ledger->needsLowCreditNotice($team)) {
            return;
        }

        Mail::to($email)->send(new LowCreditMail($team, $ledger->balanceUsdMicros($team), $billing->billingPageUrl($team)));
        $team->forceFill(['low_credit_notified_at' => now()])->save();
    }
}
