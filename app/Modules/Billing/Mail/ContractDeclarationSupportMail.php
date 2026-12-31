<?php

namespace App\Modules\Billing\Mail;

use App\Modules\Billing\Enums\CancellationKind;
use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Models\BillingContractDeclaration;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells support that a withdrawal or cancellation from the public form waits for
 * them, why, and how to carry it out. Replying writes to the customer.
 */
class ContractDeclarationSupportMail extends Mailable
{
    public function __construct(public BillingContractDeclaration $declaration) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [$this->declaration->email],
            subject: "CurlyDots {$this->declaration->type->value} {$this->declaration->id} needs you: {$this->reason()}",
        );
    }

    public function content(): Content
    {
        return new Content(text: 'emails.billing-contract-declaration-support', with: [
            'reason' => $this->reason(),
            'refused' => in_array($this->declaration->outcome, [ContractDeclarationOutcome::WithdrawalPeriodOver, ContractDeclarationOutcome::NotConsumer], true),
            'byHand' => $this->declaration->cancellation_kind === CancellationKind::Extraordinary,
        ]);
    }

    private function reason(): string
    {
        $declaration = $this->declaration;
        $days = (int) config('billing.declaration_verification_days');

        return match (true) {
            $declaration->outcome === ContractDeclarationOutcome::Unmatched => 'no contract found',
            $declaration->outcome === ContractDeclarationOutcome::WithdrawalPeriodOver => 'withdrawal period over',
            $declaration->outcome === ContractDeclarationOutcome::NotConsumer => 'withdrawal by a business',
            $declaration->cancellation_kind === CancellationKind::Extraordinary => 'extraordinary cancellation',
            $declaration->verification_sent_at?->lte(now()->subDays($days)) === true => "not confirmed within {$days} days",
            $declaration->verification_sent_at !== null => 'payment disputed before it was confirmed',
            default => 'unclear which contract is meant',
        };
    }
}
