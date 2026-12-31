<?php

namespace App\Modules\Billing\Mail;

use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Enums\ContractDeclarationType;
use App\Modules\Billing\Models\BillingContractDeclaration;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The receipt of a withdrawal (§ 356a BGB) or cancellation (§ 312k BGB) that needs
 * no confirmation (any more), in the language of the form: everything the customer
 * submitted, when we received it, when the contract ends, or that we found no
 * contract or a person reviews it.
 */
class ContractDeclarationReceiptMail extends Mailable
{
    public function __construct(public BillingContractDeclaration $declaration)
    {
        $this->locale($declaration->locale);
    }

    public function envelope(): Envelope
    {
        $subject = $this->title();
        $number = $this->declaration->contract_number;

        return new Envelope(
            replyTo: [(string) config('billing.support_email')],
            subject: $number === null || $this->declaration->outcome === ContractDeclarationOutcome::Unmatched ? $subject : "{$subject} ({$number})",
        );
    }

    public function content(): Content
    {
        $declaration = $this->declaration;
        $contract = $declaration->contract;

        return new Content(
            view: 'emails.billing-contract-declaration-receipt',
            with: [
                'title' => $this->title(),
                'declaration' => $declaration,
                'isWithdrawal' => $declaration->type === ContractDeclarationType::Withdrawal,
                'receivedAt' => ContractConfirmationMail::date($declaration->created_at, 'datetime'),
                'effectiveAt' => ContractConfirmationMail::date($declaration->effective_at),
                'requestedEnd' => ContractConfirmationMail::date($declaration->requested_effective_date),
                'refund' => $declaration->refunded_cents > 0 ? $this->money((int) $declaration->refunded_cents) : null,
                'refundOwed' => $declaration->refund_due_cents > 0 && $declaration->refunded_cents === null
                    ? $this->money((int) $declaration->refund_due_cents)
                    : null,
                'withdrawalEndsAt' => ContractConfirmationMail::date($contract?->withdrawalPeriodEndsAt()),
                'cancelUrl' => ContractConfirmationMail::frontendUrl('/cancel-contracts', $declaration->contract_number),
                'supportEmail' => (string) config('billing.support_email'),
                'supportPhone' => (string) config('billing.support_phone'),
            ],
        );
    }

    private function title(): string
    {
        return $this->declaration->outcome === ContractDeclarationOutcome::Unmatched
            ? self::notFoundSubject($this->declaration)
            : (string) __('billing.receipt.subject_'.$this->declaration->type->value);
    }

    public static function notFoundSubject(BillingContractDeclaration $declaration): string
    {
        $key = 'billing.receipt.subject_not_found_'.$declaration->type->value;

        return $declaration->contract_number === null
            ? (string) __($key)
            : (string) __($key.'_number', ['number' => $declaration->contract_number]);
    }

    private function money(int $cents): string
    {
        $currency = $this->declaration->refund_currency ?? $this->declaration->contract->currency ?? config('billing.currency');

        return ContractConfirmationMail::money($cents, (string) $currency);
    }
}
