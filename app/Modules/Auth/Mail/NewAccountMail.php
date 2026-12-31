<?php

namespace App\Modules\Auth\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells the operator about each new account.
 */
class NewAccountMail extends Mailable
{
    use Queueable;

    public function __construct(
        public string $userName,
        public string $userEmail,
        public int $accounts,
        public int $limit,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "New CurlyDots account: {$this->userEmail}");
    }

    public function content(): Content
    {
        return new Content(text: 'emails.new-account');
    }
}
