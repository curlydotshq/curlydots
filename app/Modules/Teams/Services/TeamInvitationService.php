<?php

namespace App\Modules\Teams\Services;

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Mail\TeamInvitationMail;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class TeamInvitationService
{
    private const SIGNUP_KEY = 'team_invitation.signup';

    public function createInvitation(Team $team, User $inviter, string $email, string $role): TeamInvitation
    {
        $normalizedEmail = trim(mb_strtolower($email));

        TeamInvitation::query()
            ->where('team_id', $team->id)
            ->where('email', $normalizedEmail)
            ->delete();

        $issuedToken = $this->issueToken();

        $invitation = TeamInvitation::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => $team->id,
            'inviter_id' => $inviter->id,
            'email' => $normalizedEmail,
            'role' => $role,
            'token_hash' => $issuedToken['token_hash'],
            'expires_at' => now()->addDays(30),
        ]);

        $this->sendInvitation($invitation, $issuedToken['token']);

        return $invitation;
    }

    public function resendInvitation(TeamInvitation $invitation): TeamInvitation
    {
        $token = $this->refreshInvitationToken($invitation);

        $this->sendInvitation($invitation, $token);

        return $invitation->refresh();
    }

    public function refreshInvitationToken(TeamInvitation $invitation): string
    {
        $issuedToken = $this->issueToken();

        $invitation->forceFill([
            'token_hash' => $issuedToken['token_hash'],
            'expires_at' => now()->addDays(30),
        ])->save();

        return $issuedToken['token'];
    }

    public function buildInvitationUrl(TeamInvitation $invitation, string $token): string
    {
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');

        return sprintf(
            '%s/invitations/%s?token=%s',
            $frontendUrl,
            $invitation->uuid,
            $token,
        );
    }

    public function findValidInvitation(string $uuid, string $token): TeamInvitation
    {
        $tokenHash = $this->hashToken($token);

        return TeamInvitation::query()
            ->where('uuid', $uuid)
            ->where('token_hash', $tokenHash)
            ->where('expires_at', '>', now())
            ->firstOrFail();
    }

    /**
     * Lets a visitor who opened the link of their invitation sign up in this session.
     */
    public function rememberForSignup(TeamInvitation $invitation): void
    {
        if (request()->hasSession()) {
            request()->session()->put(self::SIGNUP_KEY, ['uuid' => $invitation->uuid, 'token_hash' => $invitation->token_hash]);
        }
    }

    /**
     * Knowing an invited address is not enough: the visitor must have opened the emailed
     * link, or a sign-in provider must have verified the address.
     */
    public function allowsSignup(string $email, bool $ownsEmail): bool
    {
        $opened = request()->hasSession() ? request()->session()->get(self::SIGNUP_KEY) : null;

        if (! $ownsEmail && $opened === null) {
            return false;
        }

        return TeamInvitation::query()
            ->where('email', $email)
            ->where('expires_at', '>', now())
            ->when(! $ownsEmail, fn (Builder $query) => $query->where('uuid', $opened['uuid'])->where('token_hash', $opened['token_hash']))
            ->get()
            ->contains(fn (TeamInvitation $invitation): bool => mb_strtolower($invitation->email) === mb_strtolower($email));
    }

    /**
     * Only a verified address proves that the user can read the invited mailbox. The
     * database collation also matches lookalikes such as "exämple.com" for "example.com",
     * so the addresses are compared again here.
     */
    public function nextPendingInvitationForUser(User $user): ?TeamInvitation
    {
        if (! $user->hasVerifiedEmail()) {
            return null;
        }

        return TeamInvitation::query()
            ->where('email', $user->email)
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->get()
            ->first(fn (TeamInvitation $invitation): bool => mb_strtolower($invitation->email) === mb_strtolower($user->email));
    }

    private function sendInvitation(TeamInvitation $invitation, string $token): void
    {
        $invitation->loadMissing(['team', 'inviter']);

        Mail::to($invitation->email)->send(new TeamInvitationMail(
            invitation: $invitation,
            invitationUrl: $this->buildInvitationUrl($invitation, $token),
        ));
    }

    /**
     * @return array{token: string, token_hash: string}
     */
    private function issueToken(): array
    {
        $token = Str::random(64);

        return [
            'token' => $token,
            'token_hash' => $this->hashToken($token),
        ];
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
