<?php

namespace App\Modules\Billing\Mail;

use App\Models\Team;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Carbon;

/**
 * The notice the terms refer to: AI pauses now, and the team moves to the free plan
 * if the renewal is still unpaid at the stated date.
 */
class PaymentFailedMail extends Mailable
{
    public function __construct(
        public Team $team,
        public Carbon $downgradeAt,
        public string $billingUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf('Cloud renewal payment failed for %s', $this->team->name),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.billing-payment-failed',
            with: [
                'teamName' => $this->team->name,
                'downgradeDate' => $this->downgradeAt->toFormattedDayDateString(),
                'billingUrl' => $this->billingUrl,
            ],
        );
    }
}
