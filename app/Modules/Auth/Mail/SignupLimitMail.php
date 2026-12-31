<?php

namespace App\Modules\Auth\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Warns the operator that the accounts of a day are running out.
 */
class SignupLimitMail extends Mailable
{
    use Queueable;

    public function __construct(
        public int $percent,
        public int $accounts,
        public int $limit,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "CurlyDots sign-ups at {$this->percent}% of today's limit");
    }

    public function content(): Content
    {
        return new Content(text: 'emails.signup-limit');
    }
}
