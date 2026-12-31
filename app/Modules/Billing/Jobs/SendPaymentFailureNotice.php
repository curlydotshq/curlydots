<?php

namespace App\Modules\Billing\Jobs;

use App\Models\Team;
use App\Modules\Billing\Mail\PaymentFailedMail;
use App\Modules\Billing\Services\TeamBilling;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Cashier\Cashier;
use RuntimeException;
use Throwable;

class SendPaymentFailureNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600, 10800, 21600, 43200];

    public function __construct(public int $subscriptionId) {}

    public function handle(TeamBilling $billing): void
    {
        DB::transaction(function () use ($billing): void {
            $subscription = Cashier::$subscriptionModel::query()->lockForUpdate()->find($this->subscriptionId);
            if ($subscription === null || ! $billing->needsPaymentFailureNotice($subscription)) {
                return;
            }

            /** @var Team $team */
            $team = $subscription->owner;
            $email = $team->stripeEmail();
            if (blank($email)) {
                throw new RuntimeException("No billing contact for team {$team->id}.");
            }

            $noticeAt = now();
            $downgradeAt = $noticeAt->copy()->addDays((int) config('billing.failed_payment_grace_days'));
            $sent = Mail::to($email)->send(new PaymentFailedMail($team, $downgradeAt, $billing->billingPageUrl($team)));
            if ($sent === null) {
                throw new RuntimeException("Payment failure notice was not sent for team {$team->id}.");
            }
            $subscription->forceFill(['payment_failure_notified_at' => $noticeAt])->save();
        });
    }

    /**
     * Without the notice the grace period never starts, so the team would keep the
     * Cloud plan unpaid until someone sends it.
     */
    public function failed(?Throwable $exception): void
    {
        report(new RuntimeException("Payment failure notice for subscription {$this->subscriptionId} was given up; its grace period has not started. Fix the cause and retry the failed job.", previous: $exception));
    }
}
