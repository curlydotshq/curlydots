<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use App\Modules\Billing\Services\CreditLedger;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Number;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        Event::listen(Registered::class, static function (Registered $event): void {
            if (config('billing.enabled') && $event->user instanceof User && ! $event->user->hasVerifiedEmail()) {
                $event->user->sendEmailVerificationNotification();
            }
        });

        Event::listen(Verified::class, static function (Verified $event): void {
            if (! config('billing.enabled') || ! $event->user instanceof User) {
                return;
            }

            $ledger = app(CreditLedger::class);
            $team = $ledger->starterCreditTeam($event->user);
            if ($team !== null) {
                $ledger->grantStarterCredit($team);
            }
        });

        VerifyEmail::toMailUsing(static function (User $user, string $url): MailMessage {
            $mail = (new MailMessage)
                ->subject('Confirm your email address')
                ->line('Please confirm that this is your email address for CurlyDots.');

            if (app(CreditLedger::class)->canStillGetStarterCredit($user)) {
                $amount = Number::currency((int) config('billing.credits.starter_grant_usd_micros') / 1_000_000, 'USD');
                $mail->subject("Confirm your email address to get {$amount} of free AI credit")
                    ->line("Your first team then gets {$amount} of free AI credit, which pays for AI translations.");
            }

            return $mail
                ->action('Confirm email address', $url)
                ->line('The link works for '.config('auth.verification.expire', 60).' minutes. You can request a new one in CurlyDots.')
                ->line('If you did not create an account, you can ignore this email.');
        });

        ResetPassword::createUrlUsing(function (mixed $notifiable, string $token) {
            $frontendUrl = config('app.frontend_url');

            return $frontendUrl.'/reset-password?'.http_build_query([
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ]);
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'canRegister' => Features::enabled(Features::registration()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/Register'));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
