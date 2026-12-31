<?php

namespace App\Modules\Billing\Services;

use App\Models\Project;
use App\Models\Team;
use App\Modules\Billing\Enums\TeamPlan;
use App\Modules\Billing\Exceptions\SourceKeyLimitReachedException;
use App\Modules\Billing\Jobs\SendPaymentFailureNotice;
use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Subscription;

/**
 * A team's plan and the limits that follow from it. Everything here is a no-op
 * while billing is disabled, as on self-hosted installations.
 */
class TeamBilling
{
    public const SUBSCRIPTION_TYPE = 'default';

    /** Stripe statuses a subscription never leaves. */
    public const ENDED_STATUSES = ['canceled', 'incomplete_expired'];

    /**
     * Only one request at a time may change what a team buys or its customer at Stripe.
     */
    public static function checkoutLockKey(Team $team): string
    {
        return 'billing:checkout:'.$team->id;
    }

    public function enabled(): bool
    {
        return (bool) config('billing.enabled');
    }

    /**
     * The subscription that decides the plan: the newest running one, else the newest
     * that ended. One whose first payment is open replaces neither until it is paid,
     * and one whose first payment never came does not count.
     */
    public function subscription(Team $team): ?Subscription
    {
        $subscriptions = $team->subscriptions
            ->whereInstanceOf(Subscription::class)
            ->where('type', self::SUBSCRIPTION_TYPE)
            ->where('stripe_status', '!=', 'incomplete_expired');
        $started = $subscriptions->where('stripe_status', '!=', 'incomplete');

        return $started->first(fn (Subscription $subscription): bool => $subscription->stripe_status !== 'canceled' && ! $subscription->ended())
            ?? $started->first()
            ?? $subscriptions->first();
    }

    /**
     * A team whose renewal payment failed keeps the Cloud plan until the grace period
     * after our notice ends, even if Stripe cancels the subscription for it before, so
     * its uploads keep working; only AI work pauses.
     */
    public function plan(Team $team): TeamPlan
    {
        $subscription = $this->subscription($team);

        if ($subscription === null) {
            return TeamPlan::Free;
        }

        if ($this->isFailedPayment($subscription)) {
            $downgradeAt = $this->downgradeAt($subscription);

            return $downgradeAt === null || $downgradeAt->isFuture() ? TeamPlan::Cloud : TeamPlan::Free;
        }

        return $subscription->valid() ? TeamPlan::Cloud : TeamPlan::Free;
    }

    /**
     * Whether AI work pauses for an unpaid renewal. The pause ends with the grace
     * period, when the team continues as any team on the free plan.
     */
    public function hasFailedPayment(Team $team): bool
    {
        $subscription = $this->subscription($team);

        return $subscription !== null && $this->isFailedPayment($subscription) && $this->plan($team) === TeamPlan::Cloud;
    }

    /**
     * When a team with an unpaid renewal falls back to the free plan: the grace
     * period after we emailed the owner. Null until the notice is sent.
     */
    public function failedPaymentDowngradeAt(Team $team): ?Carbon
    {
        $subscription = $this->subscription($team);

        return $subscription !== null && $this->isFailedPayment($subscription) ? $this->downgradeAt($subscription) : null;
    }

    /**
     * Sends the owner our notice once when a renewal fails, which starts the grace
     * period, and forgets it once the subscription is paid again.
     */
    public function syncPaymentFailure(Subscription $subscription): void
    {
        $notifiedAt = $subscription->getAttribute('payment_failure_notified_at');

        if (! $this->isFailedPayment($subscription)) {
            if ($notifiedAt !== null) {
                $subscription->forceFill(['payment_failure_notified_at' => null])->save();
            }

            return;
        }

        if ($this->needsPaymentFailureNotice($subscription)) {
            SendPaymentFailureNotice::dispatch($subscription->getKey());
        }
    }

    /**
     * A failed subscription the team already replaced needs no notice.
     */
    public function needsPaymentFailureNotice(Subscription $subscription): bool
    {
        /** @var Team $team */
        $team = $subscription->owner;

        return $this->isFailedPayment($subscription)
            && $subscription->getAttribute('payment_failure_notified_at') === null
            && ($this->subscription($team)?->is($subscription) ?? false);
    }

    public function billingPageUrl(Team $team, ?string $checkout = null): string
    {
        $url = rtrim((string) config('app.frontend_url'), '/')."/t/{$team->slug}/billing";

        return $checkout === null ? $url : $url.'?checkout='.$checkout;
    }

    /**
     * Keeps who the team buys as; without a company name and VAT ID, as an individual.
     * The country is only set once the owner saved these details on the billing page.
     */
    public function saveBillingDetails(Team $team, ?string $companyName, ?string $vatId, ?string $country = null): void
    {
        $team->forceFill([
            'billing_company_name' => $companyName,
            'billing_vat_id' => $vatId,
            'billing_country' => $country ?? $team->billing_country,
        ])->save();
    }

    public function isFailedPayment(Subscription $subscription): bool
    {
        return in_array($subscription->stripe_status, ['past_due', 'unpaid'], true)
            || ($subscription->stripe_status === 'canceled' && $subscription->getAttribute('cancellation_reason') === 'payment_failed');
    }

    private function downgradeAt(Subscription $subscription): ?Carbon
    {
        $notifiedAt = $subscription->getAttribute('payment_failure_notified_at');

        return $notifiedAt === null
            ? null
            : Carbon::parse($notifiedAt)->addDays((int) config('billing.failed_payment_grace_days'));
    }

    public function sourceKeyLimit(Team $team): ?int
    {
        if (! $this->enabled() || $this->plan($team) === TeamPlan::Cloud) {
            return null;
        }

        return (int) config('billing.free.source_key_limit');
    }

    public function sourceKeyCount(Team $team): int
    {
        return TranslationKey::query()
            ->whereIn('project_id', $team->projects()->select('id'))
            ->count();
    }

    /**
     * Serialize admission and writes across all projects sharing a team's limit.
     * Acquire the team lock before any consistent reads or project locks.
     *
     * @template T
     *
     * @param  list<string>  $keys
     * @param  callable(): T  $write
     * @return T
     */
    public function withSourceKeyCapacity(Project $project, array $keys, callable $write): mixed
    {
        return DB::transaction(function () use ($project, $keys, $write) {
            if ($this->enabled()) {
                $team = Team::query()->lockForUpdate()->findOrFail($project->team_id);
                $this->ensureRoomForSourceKeys($team, $project, $keys);
            }

            return $write();
        });
    }

    /** @param  list<string>  $keys */
    private function ensureRoomForSourceKeys(Team $team, Project $project, array $keys): void
    {
        $limit = $this->sourceKeyLimit($team);

        if ($limit === null || $keys === []) {
            return;
        }

        $keys = array_values(array_unique($keys));
        $existing = 0;
        foreach (array_chunk($keys, 500) as $chunk) {
            $existing += $project->translationKeys()->whereIn('key', $chunk)->count();
        }

        $newKeys = count($keys) - $existing;
        $used = $this->sourceKeyCount($team);

        if ($newKeys > 0 && $used + $newKeys > $limit) {
            throw new SourceKeyLimitReachedException($limit, $used, $newKeys);
        }
    }
}
