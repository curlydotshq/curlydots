<?php

namespace App\Modules\Billing\Mail;

use App\Modules\Billing\Enums\ContractDeclarationType;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Models\BillingContractDeclaration;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Carbon;

/**
 * Asks the contract's email address on file to confirm a withdrawal or
 * cancellation sent through the public form, and is its immediate receipt
 * (§ 312k, § 356a BGB): what was submitted and when it arrived. When the number
 * given was wrong, it says so and offers the contract probably meant. The link
 * opens a page with a confirm button, so mail scanners that open links do not
 * confirm anything.
 */
class ContractDeclarationVerificationMail extends Mailable
{
    public function __construct(public BillingContractDeclaration $declaration, public string $token, public ?Carbon $endsAt)
    {
        $this->locale($declaration->locale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(replyTo: [(string) config('billing.support_email')], subject: $this->title());
    }

    public function content(): Content
    {
        $declaration = $this->declaration;
        $number = $declaration->contract?->number;
        $query = http_build_query(['declaration' => $declaration->id, 'token' => $this->token, 'lang' => $declaration->locale]);
        $button = 'billing.verification.button_'.$declaration->type->value;

        return new Content(
            view: 'emails.billing-contract-declaration-verification',
            with: [
                'title' => $this->title(),
                'declaration' => $declaration,
                'contractNumber' => $number,
                'suggested' => $this->isSuggestion(),
                'isPlan' => $declaration->contract?->kind === ContractKind::Plan,
                'isWithdrawal' => $declaration->type === ContractDeclarationType::Withdrawal,
                'receivedAt' => ContractConfirmationMail::date($declaration->created_at, 'datetime'),
                'requestedEnd' => ContractConfirmationMail::date($declaration->requested_effective_date),
                'endDate' => ContractConfirmationMail::date($this->endsAt),
                'button' => $this->isSuggestion() ? __($button.'_number', ['number' => $number]) : __($button),
                'confirmUrl' => rtrim((string) config('app.frontend_url'), '/').'/contracts/confirm?'.$query,
                'validUntil' => ContractConfirmationMail::date($declaration->verification_sent_at?->copy()->addDays((int) config('billing.declaration_verification_days')), 'datetime'),
                'supportEmail' => (string) config('billing.support_email'),
                'supportPhone' => (string) config('billing.support_phone'),
            ],
        );
    }

    private function title(): string
    {
        return $this->isSuggestion()
            ? ContractDeclarationReceiptMail::notFoundSubject($this->declaration)
            : (string) __('billing.verification.subject_'.$this->declaration->type->value, ['number' => $this->declaration->contract?->number]);
    }

    /**
     * Whether the customer gave another number than that of the contract found.
     */
    private function isSuggestion(): bool
    {
        $given = $this->declaration->contract_number;

        return $given !== null && strtoupper(trim($given)) !== $this->declaration->contract?->number;
    }
}
