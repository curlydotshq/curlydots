<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Data\ProviderRedirectData;
use App\Modules\Auth\Data\SocialIdentity;
use App\Modules\Auth\Enums\SocialProvider;
use App\Modules\Auth\Exceptions\SignupLimitReachedException;
use App\Modules\Auth\Services\SocialIdentityClient;
use App\Modules\Auth\Services\SocialLoginService;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Throwable;

class SocialLoginController extends Controller
{
    private const ATTEMPT_KEY = 'social_login.attempt';

    private const SETTINGS_PATH = '/settings/profile';

    public function __construct(
        private SocialIdentityClient $client,
        private SocialLoginService $socialLogin,
    ) {}

    public function redirect(Request $request, SocialProvider $provider): SymfonyRedirectResponse
    {
        abort_unless($provider->isAvailable(), 404);

        $redirect = $this->localPath($request->query('redirect'));

        if ($request->user() !== null) {
            return $this->toFrontend($redirect ?? '/dashboard');
        }

        return $this->startAttempt($request, $provider, [
            'redirect' => $redirect,
            'remember' => $request->boolean('remember'),
            'connect_user_id' => null,
        ]);
    }

    /**
     * Start linking a provider to the signed-in user. The browser continues at the returned
     * URL. This is not a plain link, so other websites cannot start it.
     */
    public function connect(Request $request, SocialProvider $provider): ProviderRedirectData
    {
        abort_unless($provider->isAvailable(), 404);

        /** @var User $user */
        $user = $request->user();

        abort_if($user->password === null, 403, 'Set a password before you connect an account.');

        return new ProviderRedirectData(url: $this->startAttempt($request, $provider, [
            'redirect' => null,
            'remember' => false,
            'connect_user_id' => $user->id,
        ])->getTargetUrl());
    }

    /**
     * Bind the attempt to the provider and OAuth state it was started with.
     *
     * @param  array{redirect: string|null, remember: bool, connect_user_id: int|null}  $attempt
     */
    private function startAttempt(Request $request, SocialProvider $provider, array $attempt): SymfonyRedirectResponse
    {
        $response = $this->client->redirect($provider);

        $request->session()->put(self::ATTEMPT_KEY, [
            ...$attempt,
            'provider' => $provider->value,
            'state' => $request->session()->get('state'),
        ]);

        return $response;
    }

    public function callback(Request $request, SocialProvider $provider): RedirectResponse
    {
        abort_unless($provider->isAvailable(), 404);

        /** @var array{redirect: string|null, remember: bool, connect_user_id: int|null, provider: string, state: string}|null $attempt */
        $attempt = $request->session()->get(self::ATTEMPT_KEY);
        $state = $request->query('state');

        if ($attempt === null || $attempt['provider'] !== $provider->value || ! is_string($state) || ! hash_equals($attempt['state'], $state)) {
            return $this->toFrontend($request->user() === null ? '/login' : self::SETTINGS_PATH, ['social_error' => 'expired']);
        }

        $request->session()->forget(self::ATTEMPT_KEY);
        $isConnecting = $attempt['connect_user_id'] !== null;

        if (! $isConnecting && $request->user() !== null) {
            return $this->toFrontend($attempt['redirect'] ?? '/dashboard');
        }

        $identity = $this->identity($request, $provider);

        if (is_string($identity)) {
            return $this->toFrontend($isConnecting ? self::SETTINGS_PATH : '/login', ['social_error' => $identity, 'redirect' => $attempt['redirect']]);
        }

        return $isConnecting
            ? $this->finishConnecting($request, $identity, $attempt['connect_user_id'])
            : $this->signIn($request, $identity, $attempt);
    }

    private function finishConnecting(Request $request, SocialIdentity $identity, int $userId): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User || $user->id !== $userId) {
            return $this->toFrontend('/login', ['social_error' => 'expired']);
        }

        $isLinked = $this->socialLogin->findUser($identity)?->is($user)
            || $this->socialLogin->link($user, $identity->provider, $identity->id);

        return $this->toFrontend(self::SETTINGS_PATH, $isLinked ? [] : ['social_error' => 'already_connected']);
    }

    /**
     * @param  array{redirect: string|null, remember: bool}  $attempt
     */
    private function signIn(Request $request, SocialIdentity $identity, array $attempt): RedirectResponse
    {
        $this->socialLogin->forgetPendingAccount($request->session());

        $redirect = ['redirect' => $attempt['redirect']];
        $user = $this->socialLogin->findUser($identity);

        if ($user === null) {
            if ($identity->email === null) {
                return $this->toFrontend('/login', ['social_error' => 'no_verified_email', ...$redirect]);
            }

            $existingUser = User::query()->where('email', $identity->email)->first();

            if ($existingUser !== null) {
                if ($existingUser->socialAccounts()->where('provider', $identity->provider)->exists()) {
                    return $this->toFrontend('/login', ['social_error' => 'other_account_connected', ...$redirect]);
                }

                $this->socialLogin->rememberPendingAccount($request->session(), $identity, $existingUser);

                return $this->toFrontend('/connect-account', $redirect);
            }

            try {
                $user = $this->socialLogin->createUser($identity);
            } catch (UniqueConstraintViolationException) {
                return $this->toFrontend('/login', ['social_error' => 'failed', ...$redirect]);
            } catch (SignupLimitReachedException $exception) {
                return $this->toFrontend('/login', ['social_error' => $exception->reason, ...$redirect]);
            }
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $user->id, 'login.remember' => $attempt['remember']]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return $this->toFrontend('/two-factor-challenge', $redirect);
        }

        Auth::guard('web')->login($user, $attempt['remember']);

        return $this->toFrontend($attempt['redirect'] ?? '/dashboard');
    }

    /**
     * The identity from the provider, or the code of the error to show.
     */
    private function identity(Request $request, SocialProvider $provider): SocialIdentity|string
    {
        if ($request->filled('error')) {
            return $request->query('error') === 'access_denied' ? 'cancelled' : 'failed';
        }

        try {
            return $this->client->identity($provider);
        } catch (InvalidStateException) {
            return 'expired';
        } catch (Throwable $exception) {
            report($exception);

            return $exception instanceof GuzzleException && ! $exception instanceof ClientException ? 'unavailable' : 'failed';
        }
    }

    /**
     * Only paths inside the app are allowed as a redirect target.
     */
    private function localPath(mixed $path): ?string
    {
        return is_string($path) && preg_match('#^/(?![/\\\\])[^\x00-\x20\x7F\\\\]*$#D', $path) === 1 ? $path : null;
    }

    /**
     * @param  array<string, string|null>  $query
     */
    private function toFrontend(string $path, array $query = []): RedirectResponse
    {
        $queryString = http_build_query($query);

        return redirect()->away(rtrim((string) config('app.frontend_url'), '/').$path.($queryString === '' ? '' : '?'.$queryString));
    }
}
