<?php

namespace App\Modules\Billing\Mail;

use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\LocalPrices;
use App\Modules\Billing\Services\TermsVersions;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use RuntimeException;

/**
 * The contract confirmation on a durable medium (§ 312f BGB): what was bought, its
 * price and term, how to cancel, the early-start consent, and the terms with the
 * withdrawal notice.
 */
class ContractConfirmationMail extends Mailable
{
    /**
     * @param  array{presentment_amount: int, presentment_currency: string}|null  $presentment  What the buyer paid, when Stripe converted the price.
     */
    public function __construct(
        public BillingContract $contract,
        private ?int $paidCents = null,
        private ?int $vatCents = null,
        private ?array $presentment = null,
    ) {
        $this->locale($contract->locale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: (string) __('billing.confirmation.subject', ['number' => $this->contract->number]),
        );
    }

    public function content(): Content
    {
        $contract = $this->contract;
        $purchase = $contract->kind === ContractKind::Credit
            ? CreditTransaction::query()
                ->where('type', CreditTransactionType::Purchase)
                ->where('stripe_checkout_session_id', $contract->stripe_checkout_session_id)
                ->first()
            : null;
        $paid = $this->paidCents ?? $purchase?->paid_cents;

        return new Content(
            view: 'emails.billing-contract-confirmation',
            with: [
                'contract' => $contract,
                'teamName' => $contract->team?->name,
                'isPlan' => $contract->kind === ContractKind::Plan,
                'isYearly' => $contract->billing_interval === BillingInterval::Yearly,
                'price' => self::money($contract->price_cents, $contract->currency),
                'credit' => $purchase === null ? null : self::money(intdiv($purchase->amount_usd_micros, 10_000), LocalPrices::CREDIT_CURRENCY),
                'chargedTotal' => $paid === null ? null : self::money($paid, $contract->currency),
                'chargedVat' => $paid === null ? null : self::money($this->vatCents ?? ($paid - $contract->price_cents), $contract->currency),
                'paidLocally' => $this->presentment === null || $this->presentment['presentment_currency'] === $contract->currency ? null
                    : self::money($this->presentment['presentment_amount'], $this->presentment['presentment_currency']),
                'consent' => BillingContract::earlyStartConsent($contract->locale),
                'concludedAt' => self::date($contract->concluded_at, 'datetime'),
                'consentedAt' => self::date($contract->early_start_consented_at, 'datetime'),
                'withdrawalEndsAt' => self::date($contract->withdrawalPeriodEndsAt()),
                'termsVersion' => $contract->terms_version,
                'termsUrl' => self::legalUrl('terms_url'),
                'privacyUrl' => self::legalUrl('privacy_url'),
                'withdrawUrl' => self::frontendUrl('/withdraw', $contract->number),
                'cancelUrl' => self::frontendUrl('/cancel-contracts', $contract->number),
                'supportEmail' => (string) config('billing.support_email'),
                'supportPhone' => (string) config('billing.support_phone'),
            ],
        );
    }

    /**
     * The terms the buyer accepted, in the contract's language and version, with
     * the withdrawal notice and the model withdrawal form (section 17), as a file
     * the buyer keeps. Every send, retries included, uses the version stored on
     * the contract; a missing or changed file fails the send instead of sending
     * other terms.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $contract = $this->contract;

        if ($contract->terms_version === null || $contract->terms_sha256 === null) {
            throw new RuntimeException("Contract {$contract->number} has no accepted terms version.");
        }

        $document = app(TermsVersions::class)->document($contract->terms_version, $contract->locale, $contract->terms_sha256);
        $html = view('emails.billing-terms', [
            'locale' => $contract->locale,
            'version' => $contract->terms_version,
            'terms' => $document['terms'],
            'contractNumber' => $contract->number,
            'acceptedAt' => self::date($contract->created_at, 'datetime'),
        ])->render();
        $name = ($contract->locale === 'de' ? 'CurlyDots-AGB-' : 'CurlyDots-terms-').$contract->terms_version.'.html';

        return [Attachment::fromData(fn (): string => $html, $name)->withMime('text/html')];
    }

    /**
     * An amount as the email's language writes it: €90.00 or 90,00 €.
     */
    public static function money(int $cents, string $currency): string
    {
        return (string) Number::currency($cents / LocalPrices::minorUnits($currency), strtoupper($currency), app()->getLocale());
    }

    /**
     * @param  'date'|'datetime'  $format
     */
    public static function date(?Carbon $date, string $format = 'date'): ?string
    {
        if ($date === null) {
            return null;
        }

        $localized = $date->copy();
        $localized->locale(app()->getLocale());

        return $localized->isoFormat((string) __('billing.formats.'.$format));
    }

    /**
     * A legal page in the email's language: billing.terms_url or billing.terms_url_de.
     */
    public static function legalUrl(string $key): string
    {
        $localized = config('billing.'.$key.'_'.app()->getLocale());

        return is_string($localized) && $localized !== '' ? $localized : (string) config('billing.'.$key);
    }

    /**
     * A page of the app in the email's language, with the contract filled in when known.
     */
    public static function frontendUrl(string $path, ?string $contractNumber): string
    {
        $query = array_filter(['contract' => $contractNumber, 'lang' => app()->getLocale()]);

        return rtrim((string) config('app.frontend_url'), '/').$path.'?'.http_build_query($query);
    }
}
