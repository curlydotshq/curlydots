<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use App\Modules\Auth\Data\SocialIdentity;
use App\Modules\Auth\Enums\SocialProvider;
use App\Modules\Auth\Models\SocialAccount;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

class SocialLoginService
{
    private const PENDING_KEY = 'social_login.pending';

    private const PENDING_MINUTES = 60;

    public function __construct(private SignupLimit $signupLimit) {}

    public function findUser(SocialIdentity $identity): ?User
    {
        return SocialAccount::query()
            ->with('user')
            ->where('provider', $identity->provider)
            ->where('provider_user_id', $identity->id)
            ->first()
            ?->user;
    }

    public function createUser(SocialIdentity $identity): User
    {
        return $this->signupLimit->create((string) $identity->email, fn (): User => DB::transaction(function () use ($identity): User {
            $user = new User(['name' => $identity->name, 'email' => $identity->email]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $user->socialAccounts()->create([
                'provider' => $identity->provider,
                'provider_user_id' => $identity->id,
            ]);

            return $user;
        }), ownsEmail: true);
    }

    /**
     * Returns false when the user or the provider identity is already linked elsewhere.
     */
    public function link(User $user, SocialProvider $provider, string $providerUserId): bool
    {
        try {
            $user->socialAccounts()->create([
                'provider' => $provider,
                'provider_user_id' => $providerUserId,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Remember an identity whose email belongs to an existing user. It is linked only
     * after that user confirms their password for it, because the account's email address
     * may never have been verified and could have been registered by someone else. An older
     * two-factor challenge is dropped, because it may not have started with a password.
     */
    public function rememberPendingAccount(Session $session, SocialIdentity $identity, User $user): void
    {
        $session->forget(['login.id', 'login.remember']);
        $session->put(self::PENDING_KEY, [
            'provider' => $identity->provider->value,
            'provider_user_id' => $identity->id,
            'user_id' => $user->id,
            'expires_at' => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp(),
            'password_confirmed' => false,
        ]);
    }

    public function forgetPendingAccount(Session $session): void
    {
        $session->forget(self::PENDING_KEY);
    }

    /**
     * @return array{provider: string, provider_user_id: string, user_id: int, expires_at: int, password_confirmed: bool}|null
     */
    public function pendingAccount(Session $session): ?array
    {
        /** @var array{provider: string, provider_user_id: string, user_id: int, expires_at: int, password_confirmed: bool}|null $pending */
        $pending = $session->get(self::PENDING_KEY);

        return $pending !== null && $pending['expires_at'] > now()->getTimestamp() ? $pending : null;
    }

    /**
     * A password sign-in now waits for its two-factor code. Keep the remembered link only
     * if that sign-in was made to connect the provider.
     */
    public function handleTwoFactorChallenge(TwoFactorAuthenticationChallenged $event): void
    {
        $session = request()->session();
        $pending = $this->pendingAccount($session);

        if ($pending !== null && $this->confirmsPassword($event->user, $pending)) {
            $session->put(self::PENDING_KEY, [...$pending, 'password_confirmed' => true]);
        } else {
            $this->forgetPendingAccount($session);
        }
    }

    /**
     * Finish a remembered link once its user has confirmed the password and any two-factor
     * step. An earlier password confirmation may belong to another user, so it is dropped.
     */
    public function handleLogin(Login $event): void
    {
        if (! request()->hasSession()) {
            return;
        }

        $session = request()->session();
        $pending = $this->pendingAccount($session);
        $this->forgetPendingAccount($session);
        $session->forget('auth.password_confirmed_at');

        if ($pending === null || ! $event->user instanceof User || $event->user->id !== $pending['user_id']) {
            return;
        }

        if ($pending['password_confirmed'] || $this->confirmsPassword($event->user, $pending)) {
            $this->link($event->user, SocialProvider::from($pending['provider']), $pending['provider_user_id']);
        }
    }

    /**
     * Whether this request is the password form that connects the pending provider. Fortify
     * has already checked the password when it dispatches the events handled above.
     *
     * @param  array{user_id: int}  $pending
     */
    private function confirmsPassword(mixed $user, array $pending): bool
    {
        return $user instanceof User
            && $user->id === $pending['user_id']
            && request()->routeIs('login.store')
            && request()->boolean('connect_provider');
    }
}
