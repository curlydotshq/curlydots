<?php

namespace App\Modules\Billing\Mail;

use App\Models\Team;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class LowCreditMail extends Mailable
{
    public function __construct(
        public Team $team,
        public int $balanceUsdMicros,
        public string $billingUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->headline());
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.billing-low-credit',
            with: ['headline' => $this->headline(), 'isUsedUp' => $this->isUsedUp(), 'billingUrl' => $this->billingUrl],
        );
    }

    private function headline(): string
    {
        return $this->isUsedUp()
            ? sprintf('The AI credit of %s is used up', $this->team->name)
            : sprintf('%s has $%s of AI credit left', $this->team->name, number_format($this->cents() / 100, 2));
    }

    private function isUsedUp(): bool
    {
        return $this->cents() <= 0;
    }

    private function cents(): int
    {
        return intdiv($this->balanceUsdMicros, 10_000);
    }
}
