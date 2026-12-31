<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use App\Modules\Auth\Exceptions\SignupLimitReachedException;
use App\Modules\Auth\Mail\NewAccountMail;
use App\Modules\Auth\Mail\SignupLimitMail;
use App\Modules\Teams\Services\TeamInvitationService;
use Closure;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Decides whether a new account may be created. With REGISTRATION=invited, only the first
 * account and people who opened their invitation may sign up.
 *
 * Caps the accounts the hosted version creates per day in Germany, because each can
 * claim free AI credit, and emails the operator about them. One visitor's network gets
 * only a few of them. Deleting an account does not make room for another one.
 */
class SignupLimit
{
    private const WARN_AT_PERCENT = [50, 80, 100];

    public function __construct(private TeamInvitationService $invitations) {}

    /**
     * @param  Closure(): User  $createUser
     * @param  bool  $ownsEmail  Whether a sign-in provider has verified the address
     *
     * @throws SignupLimitReachedException
     */
    public function create(string $email, Closure $createUser, bool $ownsEmail = false): User
    {
        if (config('auth.registration') === 'open') {
            return $this->createWithinLimits($createUser);
        }

        // One at a time, so that two people cannot both create the first account
        return Cache::lock('invited-signup', 30)->block(10, function () use ($email, $createUser, $ownsEmail): User {
            if (User::query()->exists() && ! $this->invitations->allowsSignup($email, $ownsEmail)) {
                throw SignupLimitReachedException::invitedOnly();
            }

            return $this->createWithinLimits($createUser);
        });
    }

    /**
     * @param  Closure(): User  $createUser
     */
    private function createWithinLimits(Closure $createUser): User
    {
        if (! config('billing.enabled')) {
            return $createUser();
        }

        $day = now('Europe/Berlin')->toDateString();
        if (RateLimiter::hit("signups:{$day}:{$this->network()}", 86400) > (int) config('billing.signups.daily_limit_per_ip')) {
            throw SignupLimitReachedException::network();
        }

        $limit = (int) config('billing.signups.daily_limit');
        [$user, $accounts] = DB::transaction(function () use ($createUser, $day, $limit): array {
            DB::table('daily_signups')->upsert(['day' => $day, 'accounts' => 1], ['day'], ['accounts' => DB::raw('accounts + 1')]);
            $accounts = (int) DB::table('daily_signups')->where('day', $day)->value('accounts');
            if ($accounts > $limit) {
                throw SignupLimitReachedException::total();
            }

            return [$createUser(), $accounts];
        }, 3);

        $this->notify(new NewAccountMail($user->name, $user->email, $accounts, $limit));
        foreach (self::WARN_AT_PERCENT as $percent) {
            if ($accounts === (int) ceil($limit * $percent / 100)) {
                $this->notify(new SignupLimitMail($percent, $accounts, $limit));
            }
        }

        return $user;
    }

    /**
     * The visitor's IPv4 address, or the /64 network of an IPv6 address, because one
     * connection can use any address in it.
     */
    private function network(): string
    {
        $address = (string) request()->ip();

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
            ? $address
            : bin2hex(substr((string) inet_pton($address), 0, 8));
    }

    /**
     * The account exists by now, so a failing queue must not break the sign-up.
     */
    private function notify(Mailable $mail): void
    {
        rescue(fn () => Mail::to((string) config('billing.signups.notify_email'))->queue($mail));
    }
}
