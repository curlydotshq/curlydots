<?php

namespace App\Modules\Billing\Controllers;

use App\Models\Team;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Services\BillingContracts;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\StripeBillingClient;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Translations\Jobs\ResumeTeamTranslationsJob;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Laravel\Cashier\Subscription;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cashier keeps subscriptions in sync from Stripe's events; this concludes contracts.
 * Every event must carry a valid Stripe signature, because a forged
 * checkout.session.completed would otherwise mint credit.
 */
class StripeWebhookController extends WebhookController
{
    public function handleWebhook(Request $request): Response
    {
        abort_if(blank(config('cashier.webhook.secret')), 503, 'The Stripe webhook secret is not configured.');

        return parent::handleWebhook($request);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionCreated(array $payload): Response
    {
        return $this->withSubscriptionLock($payload, fn (): Response => parent::handleCustomerSubscriptionCreated($payload));
    }

    /**
     * Cashier syncs the status; a failed renewal also starts our notice and grace period.
     * Stripe never revives an ended subscription, so an update that arrives after the
     * end is older than it and changes nothing.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionUpdated(array $payload): Response
    {
        if (in_array($payload['data']['object']['status'] ?? null, TeamBilling::ENDED_STATUSES, true)) {
            return $this->endSubscription($payload);
        }

        $response = $this->withSubscriptionLock($payload, fn (): Response => in_array($this->storedSubscription($payload)?->stripe_status, TeamBilling::ENDED_STATUSES, true)
            ? $this->successMethod()
            : parent::handleCustomerSubscriptionUpdated($payload) ?? $this->successMethod());
        $this->syncPaymentFailure($payload);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionDeleted(array $payload): Response
    {
        return $this->endSubscription($payload);
    }

    /**
     * Records the end of a subscription and why Stripe ended it. The row is kept, or
     * created if we never saw the subscription, so late events cannot start it again.
     * A plan that ended unpaid also ends its contract, and open invoices are voided.
     *
     * @param  array<string, mixed>  $payload
     */
    private function endSubscription(array $payload): Response
    {
        $this->withSubscriptionLock($payload, fn (): Response => DB::transaction(function () use ($payload): Response {
            $data = $payload['data']['object'];
            $subscription = $this->storedSubscription($payload);

            if ($subscription === null) {
                parent::handleCustomerSubscriptionCreated($payload);
                $subscription = $this->storedSubscription($payload);
                if (isset($data['created'])) {
                    $subscription?->forceFill(['created_at' => Carbon::createFromTimestamp($data['created'])]);
                }
            }

            $subscription?->forceFill([
                'stripe_status' => $data['status'] === 'incomplete_expired' ? 'incomplete_expired' : 'canceled',
                'trial_ends_at' => null,
                'ends_at' => $subscription->ended() ? $subscription->ends_at : now(),
                'cancellation_reason' => $subscription->getAttribute('cancellation_reason') ?? $data['cancellation_details']['reason'] ?? null,
            ])->save();

            if ($subscription?->getAttribute('cancellation_reason') === 'payment_failed') {
                BillingContract::query()
                    ->where('stripe_subscription_id', $subscription->getAttribute('stripe_id'))
                    ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $subscription->ends_at))
                    ->update(['ends_at' => $subscription->ends_at, 'updated_at' => now()]);
            }

            return $this->successMethod();
        }));
        $this->syncPaymentFailure($payload);

        $subscription = $this->storedSubscription($payload);
        if ($subscription !== null) {
            app(StripeBillingClient::class)->voidOpenInvoices($subscription);
        }

        return $this->successMethod();
    }

    /**
     * Runs outside the lock and its transaction, so a failing notice never undoes the
     * recorded status.
     *
     * @param  array<string, mixed>  $payload
     */
    private function syncPaymentFailure(array $payload): void
    {
        $subscription = $this->storedSubscription($payload);
        if ($subscription !== null) {
            app(TeamBilling::class)->syncPaymentFailure($subscription);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storedSubscription(array $payload): ?Subscription
    {
        return Cashier::$subscriptionModel::query()->where('stripe_id', $payload['data']['object']['id'] ?? null)->first();
    }

    /**
     * Stripe delivers events in parallel; this handles those of one subscription one
     * at a time. A timeout fails the webhook, and Stripe sends the event again. An
     * event that ends the pause for a failed payment starts the team's missing
     * translations.
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(): Response  $handle
     */
    private function withSubscriptionLock(array $payload, Closure $handle): Response
    {
        return Cache::lock('billing:subscription:'.$payload['data']['object']['id'], 60)->block(10, function () use ($payload, $handle): Response {
            $pausedTeam = $this->teamWithFailedPayment($payload);
            $response = $handle();

            if ($pausedTeam !== null && $this->teamWithFailedPayment($payload) === null) {
                ResumeTeamTranslationsJob::dispatch($pausedTeam->id);
            }

            return $response;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function teamWithFailedPayment(array $payload): ?Team
    {
        $team = Team::query()->where('stripe_id', $payload['data']['object']['customer'] ?? null)->first();

        return $team !== null && app(TeamBilling::class)->hasFailedPayment($team) ? $team : null;
    }

    /**
     * Refunds of credit top-ups remove the refunded credit, whoever issued them.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function handleChargeRefunded(array $payload): Response
    {
        /** @var array{payment_intent?: string|null, amount?: int, amount_refunded?: int} $charge */
        $charge = $payload['data']['object'];

        if (is_string($charge['payment_intent'] ?? null)) {
            app(CreditLedger::class)->recordRefund($charge['payment_intent'], (int) ($charge['amount'] ?? 0), (int) ($charge['amount_refunded'] ?? 0));
        }

        return $this->successMethod();
    }

    /**
     * Follows refunds our declarations started until Stripe reports them done or
     * failed.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function handleRefundUpdated(array $payload): Response
    {
        /** @var array{id?: string, status?: string} $refund */
        $refund = $payload['data']['object'];

        if (is_string($refund['id'] ?? null) && is_string($refund['status'] ?? null)) {
            app(BillingContracts::class)->syncRefund($refund['id'], $refund['status']);
        }

        return $this->successMethod();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleRefundFailed(array $payload): Response
    {
        return $this->handleRefundUpdated($payload);
    }

    /**
     * The older name of refund.updated, still sent to endpoints that subscribed to it.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function handleChargeRefundUpdated(array $payload): Response
    {
        return $this->handleRefundUpdated($payload);
    }

    /**
     * Every change of a dispute: opened, updated, funds withdrawn or reinstated,
     * closed as won or lost.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function handleChargeDisputeCreated(array $payload): Response
    {
        app(BillingContracts::class)->recordDispute($payload['data']['object']);

        return $this->successMethod();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleChargeDisputeUpdated(array $payload): Response
    {
        return $this->handleChargeDisputeCreated($payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleChargeDisputeClosed(array $payload): Response
    {
        return $this->handleChargeDisputeCreated($payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleChargeDisputeFundsWithdrawn(array $payload): Response
    {
        return $this->handleChargeDisputeCreated($payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleChargeDisputeFundsReinstated(array $payload): Response
    {
        return $this->handleChargeDisputeCreated($payload);
    }

    /**
     * Maps a plan's paid invoice to its payments, for disputes and refunds of them.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function handleInvoicePaid(array $payload): Response
    {
        app(BillingContracts::class)->recordPaidInvoice($payload['data']['object']);

        return $this->successMethod();
    }

    /**
     * Concludes the contract the buyer confirmed in our app, books bought credit and
     * sends the contract confirmation.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function handleCheckoutSessionCompleted(array $payload): Response
    {
        app(BillingContracts::class)->completeCheckout($payload['data']['object']);

        return $this->successMethod();
    }

    /**
     * Delayed payment methods, such as SEPA debit, report success separately.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function handleCheckoutSessionAsyncPaymentSucceeded(array $payload): Response
    {
        return $this->handleCheckoutSessionCompleted($payload);
    }
}
