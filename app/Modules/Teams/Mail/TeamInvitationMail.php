<?php

namespace App\Modules\Teams\Mail;

use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TeamInvitationMail extends Mailable
{
    public function __construct(
        public TeamInvitation $invitation,
        public string $invitationUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf("You're invited to join %s", $this->invitation->team->name),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.team-invitation',
            with: [
                'teamName' => $this->invitation->team->name,
                'inviterName' => $this->invitation->inviter->name,
                'invitationUrl' => $this->invitationUrl,
            ],
        );
    }
}
