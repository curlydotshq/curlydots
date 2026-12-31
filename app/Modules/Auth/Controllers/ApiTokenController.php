<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreApiTokenRequest;
use App\Models\User;
use App\Modules\Auth\Data\IssuedTokenResponseData;
use App\Modules\Auth\Data\NoContentResponseData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

class ApiTokenController extends Controller
{
    private const TWO_FACTOR_ATTEMPTS_PER_MINUTE = 5;

    /**
     * Issue a new personal access token for third-party clients.
     */
    public function store(StoreApiTokenRequest $request, TwoFactorAuthenticationProvider $twoFactor): IssuedTokenResponseData
    {
        $validated = $request->validated();

        $user = User::query()->where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $this->verifyTwoFactorCode($user, $validated['two_factor_code'] ?? '', $twoFactor);
        }

        $token = $user->createToken(
            name: $validated['device_name'],
            abilities: $validated['abilities'] ?? ['*'],
        )->plainTextToken;

        return new IssuedTokenResponseData(
            token: $token,
            token_type: 'Bearer',
        );
    }

    /**
     * Attempts are counted per user, before the code is checked, so neither many network
     * addresses nor parallel requests allow more guesses.
     */
    private function verifyTwoFactorCode(User $user, string $code, TwoFactorAuthenticationProvider $twoFactor): void
    {
        $attemptsKey = "api-token-two-factor:{$user->id}";

        if ($code !== '' && RateLimiter::hit($attemptsKey) > self::TWO_FACTOR_ATTEMPTS_PER_MINUTE) {
            abort(429, 'Too many two-factor authentication attempts. Please try again later.', [
                'Retry-After' => RateLimiter::availableIn($attemptsKey),
            ]);
        }

        if (! $twoFactor->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code)) {
            throw ValidationException::withMessages([
                'two_factor_code' => ['A valid two-factor authentication code is required.'],
            ]);
        }

        RateLimiter::clear($attemptsKey);
    }

    /**
     * Revoke the current access token.
     */
    public function destroy(Request $request): NoContentResponseData
    {
        $accessToken = $request->user()?->currentAccessToken();

        if ($accessToken) {
            $accessToken->delete();
        }

        return new NoContentResponseData();
    }
}
