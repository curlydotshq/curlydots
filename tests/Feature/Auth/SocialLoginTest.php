<?php

use App\Models\User;
use App\Modules\Auth\Data\SocialIdentity;
use App\Modules\Auth\Enums\SocialProvider;
use App\Modules\Auth\Models\SocialAccount;
use App\Modules\Auth\Services\SocialIdentityClient;
use App\Modules\Auth\Services\SocialLoginService;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->providerApi = new MockHandler;
    $this->app->instance(SocialIdentityClient::class, new SocialIdentityClient($this->providerApi));
    config()->set('external_services.mode', 'live');
    config()->set('app.frontend_url', 'https://app.test');
    config()->set('sanctum.stateful', ['app.test']);

    foreach (['google', 'github'] as $provider) {
        config()->set("services.{$provider}.client_id", 'client-id');
        config()->set("services.{$provider}.client_secret", 'client-secret');
    }
});

function jsonResponse(array $body, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

function googleResponses(array $profile = []): array
{
    return [
        jsonResponse(['access_token' => 'token']),
        jsonResponse([
            'sub' => 'google-1',
            'name' => 'Ada Lovelace',
            'email' => 'Ada@Example.com',
            'email_verified' => true,
            ...$profile,
        ]),
    ];
}

/**
 * Walk through the provider's redirect and callback the way a browser does.
 */
function socialSignIn(array $responses, string $provider = 'google', array $query = [], string $action = 'redirect')
{
    test()->providerApi->reset();
    test()->providerApi->append(...$responses);

    $state = startSocialLogin($provider, $query, $action);

    return test()->get("/auth/{$provider}/callback?".http_build_query(['code' => 'code', 'state' => $state]));
}

function startSocialLogin(string $provider, array $query = [], string $action = 'redirect'): string
{
    $location = $action === 'connect'
        ? test()->withHeader('Origin', 'https://app.test')->postJson("/api/user/connected-accounts/{$provider}")->json('url')
        : test()->get("/auth/{$provider}/redirect?".http_build_query($query))->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $sent);

    return $sent['state'];
}

function githubResponses(string $email = 'ada@example.com'): array
{
    return [
        jsonResponse(['access_token' => 'token']),
        jsonResponse(['id' => 42, 'node_id' => 'n', 'login' => 'ada', 'name' => null, 'email' => null, 'avatar_url' => '']),
        jsonResponse([['email' => $email, 'primary' => true, 'verified' => true]]),
    ];
}

test('a new visitor gets a verified account without a password', function () {
    socialSignIn(googleResponses(), query: ['redirect' => '/cli/pair?code=ABC'])
        ->assertRedirect('https://app.test/cli/pair?code=ABC');

    $user = User::query()->sole();
    $this->assertAuthenticatedAs($user, 'web');
    expect($user->email)->toBe('ada@example.com')
        ->and($user->name)->toBe('Ada Lovelace')
        ->and($user->password)->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull();
});

test('a new visitor is refused once the daily accounts are used up, a returning user is not', function (string $limit, string $error) {
    Mail::fake();
    config(['billing.enabled' => true, "billing.signups.{$limit}" => 1]);
    socialSignIn(googleResponses());
    $this->post('/logout');

    socialSignIn(googleResponses(['sub' => 'google-2', 'email' => 'new@example.com']), query: ['redirect' => '/cli/pair'])
        ->assertRedirect('https://app.test/login?social_error='.$error.'&redirect=%2Fcli%2Fpair');
    $this->assertGuest('web');
    expect(User::query()->count())->toBe(1);

    socialSignIn(googleResponses())->assertRedirect('https://app.test/dashboard');
    $this->assertAuthenticated('web');
})->with(['total' => ['daily_limit', 'signup_limit'], 'network' => ['daily_limit_per_ip', 'signup_network_limit']]);

test('with invited registration a new visitor without an invitation is refused', function () {
    config(['auth.registration' => 'invited']);
    User::factory()->create();

    socialSignIn(googleResponses())->assertRedirect('https://app.test/login?social_error=signup_invited_only');
    expect(User::query()->count())->toBe(1);

    TeamInvitation::factory()->create(['email' => 'ada@example.com', 'expires_at' => now()->addDay()]);
    socialSignIn(googleResponses())->assertRedirect('https://app.test/dashboard');
});

test('a session without a password stays signed in across api requests', function () {
    socialSignIn(googleResponses());

    foreach (range(1, 2) as $ignored) {
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'https://app.test')->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('has_password', false);
    }
});

test('an account without a password cannot be opened with an empty password', function () {
    User::factory()->withoutTwoFactor()->create(['email' => 'ada@example.com', 'password' => null]);

    foreach (['', 'anything'] as $password) {
        $this->postJson('/login', ['email' => 'ada@example.com', 'password' => $password])->assertUnprocessable();
        $this->postJson('/api/tokens', ['email' => 'ada@example.com', 'password' => $password, 'device_name' => 'ci'])
            ->assertUnprocessable();
    }
    $this->assertGuest('web');
});

test('a returning user is recognised by provider id even after the email changed', function () {
    socialSignIn(googleResponses());
    $this->postJson('/logout');

    socialSignIn(googleResponses(['email' => 'new@example.com']))->assertRedirect('https://app.test/dashboard');

    $this->assertAuthenticatedAs(User::query()->sole(), 'web');
});

test('an existing account is linked only after its password is confirmed', function () {
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'ada@example.com']);

    socialSignIn(googleResponses(), query: ['redirect' => '/teams'])
        ->assertRedirect('https://app.test/connect-account?redirect=%2Fteams');
    $this->assertGuest('web');
    $this->withHeader('Origin', 'https://app.test')->getJson('/api/auth/social')
        ->assertJson(['pending_provider' => 'google', 'pending_email' => 'ada@example.com']);

    $this->postJson('/login', ['email' => 'ada@example.com', 'password' => 'wrong', 'connect_provider' => true])->assertUnprocessable();
    expect(SocialAccount::query()->count())->toBe(0);

    $this->postJson('/login', ['email' => 'ada@example.com', 'password' => 'password', 'connect_provider' => true])->assertOk();
    expect($user->socialAccounts()->sole()->provider_user_id)->toBe('google-1');

    $this->postJson('/logout');
    socialSignIn(googleResponses())->assertRedirect('https://app.test/dashboard');
    $this->assertAuthenticatedAs($user, 'web');
});

test('signing in to a different account does not take over the pending provider', function () {
    User::factory()->withoutTwoFactor()->create(['email' => 'ada@example.com']);
    $other = User::factory()->withoutTwoFactor()->create();

    socialSignIn(googleResponses());
    $this->postJson('/login', ['email' => $other->email, 'password' => 'password', 'connect_provider' => true])->assertOk();

    expect(SocialAccount::query()->count())->toBe(0);
});

test('a pending link expires', function () {
    User::factory()->withoutTwoFactor()->create(['email' => 'ada@example.com']);

    socialSignIn(googleResponses());
    $this->travel(61)->minutes();
    $this->postJson('/login', ['email' => 'ada@example.com', 'password' => 'password', 'connect_provider' => true])->assertOk();

    expect(SocialAccount::query()->count())->toBe(0);
});

test('two-factor codes are required for linking and for later social sign-ins', function () {
    $google2fa = app(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create([
        'email' => 'ada@example.com',
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-1'])),
    ]);

    socialSignIn(googleResponses());
    $this->postJson('/login', ['email' => 'ada@example.com', 'password' => 'password', 'connect_provider' => true])->assertJson(['two_factor' => true]);
    expect(SocialAccount::query()->count())->toBe(0);
    $this->postJson('/two-factor-challenge', ['recovery_code' => 'recovery-1'])->assertNoContent();
    expect(SocialAccount::query()->count())->toBe(1);
    $this->postJson('/logout');

    socialSignIn(googleResponses(), query: ['redirect' => '/teams'])
        ->assertRedirect('https://app.test/two-factor-challenge?redirect=%2Fteams');
    $this->assertGuest('web');
    $this->postJson('/two-factor-challenge', ['code' => $google2fa->getCurrentOtp($secret)])->assertNoContent();
    $this->assertAuthenticatedAs($user, 'web');
});

test('an unverified google email neither creates nor matches an account', function () {
    socialSignIn(googleResponses(['email_verified' => false]))
        ->assertRedirect('https://app.test/login?social_error=no_verified_email');

    expect(User::query()->count())->toBe(0);
});

test('github uses the verified primary email', function () {
    socialSignIn([
        jsonResponse(['access_token' => 'token']),
        jsonResponse(['id' => 42, 'node_id' => 'n', 'login' => 'ada', 'name' => null, 'email' => 'public@example.com', 'avatar_url' => '']),
        jsonResponse([
            ['email' => 'public@example.com', 'primary' => false, 'verified' => false],
            ['email' => 'ada@example.com', 'primary' => true, 'verified' => true],
        ]),
    ], 'github')->assertRedirect('https://app.test/dashboard');

    $user = User::query()->sole();
    expect($user->email)->toBe('ada@example.com')->and($user->name)->toBe('ada');
});

test('redirect targets outside the app are ignored', function (string $target) {
    socialSignIn(googleResponses(), query: ['redirect' => $target])->assertRedirect('https://app.test/dashboard');
})->with(['https://evil.test', '//evil.test', '/\\evil.test', '.evil.test', '@evil.test', "/a\r\nX: y"]);

test('provider server errors are retried', function () {
    socialSignIn([jsonResponse([], 503), jsonResponse([], 500), ...googleResponses()])
        ->assertRedirect('https://app.test/dashboard');
});

test('provider failures return to sign-in with a reason', function (array $responses, string $reason) {
    socialSignIn($responses)->assertRedirect("https://app.test/login?social_error={$reason}");
    $this->assertGuest('web');
})->with([
    'client error' => [fn () => [jsonResponse(['error' => 'invalid_grant'], 400), ...googleResponses()], 'failed'],
    'persistent server error' => [fn () => [jsonResponse([], 503), jsonResponse([], 503), jsonResponse([], 503), ...googleResponses()], 'unavailable'],
]);

test('a cancelled or forged callback does not sign anyone in', function () {
    $this->get('/auth/google/callback?code=code&state=forged')
        ->assertRedirect('https://app.test/login?social_error=expired');

    $this->get('/auth/google/redirect');
    $this->get('/auth/google/callback?code=code&state=forged')
        ->assertRedirect('https://app.test/login?social_error=expired');

    $state = startSocialLogin('google');
    $this->get("/auth/google/callback?error=access_denied&state={$state}")
        ->assertRedirect('https://app.test/login?social_error=cancelled');

    $this->assertGuest('web');
});

test('only configured providers are offered', function () {
    config()->set('services.github.client_secret', null);

    $this->getJson('/api/auth/social')->assertOk()->assertJsonPath('providers', ['google']);
    $this->get('/auth/github/redirect')->assertNotFound();
    $this->get('/auth/gitlab/redirect')->assertNotFound();
});

test('mock mode signs in a synthetic user without contacting the provider', function () {
    config()->set('external_services.mode', 'mock');

    $location = $this->get('/auth/google/redirect')->headers->get('Location');
    expect(parse_url($location, PHP_URL_PATH))->toBe('/auth/google/callback');
    $this->get($location)->assertRedirect('https://app.test/dashboard');

    expect(User::query()->sole()->email)->toBe('google.user@example.com');
});

test('a signed-in user can connect and disconnect a provider after confirming their password', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    $this->actingAs($user, 'web')->withHeader('Origin', 'https://app.test');

    $this->postJson('/api/user/connected-accounts/google')->assertStatus(423);

    $this->postJson('/user/confirm-password', ['password' => 'password'])->assertCreated();
    socialSignIn(googleResponses(['email' => 'different@example.com']), action: 'connect')
        ->assertRedirect('https://app.test/settings/profile');
    $this->getJson('/api/user/connected-accounts')->assertJson(['providers' => ['google']]);

    $this->travel(4)->hours();
    $this->deleteJson('/api/user/connected-accounts/google')->assertStatus(423);
    $this->postJson('/user/confirm-password', ['password' => 'password']);
    $this->deleteJson('/api/user/connected-accounts/google')->assertNoContent();
    expect($user->socialAccounts()->count())->toBe(0);
});

test('a provider account that belongs to another user cannot be connected', function () {
    $owner = User::factory()->create();
    $owner->socialAccounts()->create(['provider' => 'google', 'provider_user_id' => 'google-1']);
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    socialSignIn(googleResponses(), action: 'connect')
        ->assertRedirect('https://app.test/settings/profile?social_error=already_connected');

    expect(SocialAccount::query()->sole()->user_id)->toBe($owner->id);
});

test('a user without a password can request a link to set one', function () {
    Notification::fake();
    $user = User::factory()->withoutTwoFactor()->create(['password' => null]);

    $this->actingAs($user, 'web')->postJson('/api/user/password-setup-link')->assertNoContent();

    Notification::assertSentTo($user, ResetPassword::class);
});

test('a pending provider is not linked by a sign-in that did not confirm the password for it', function (?string $password) {
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'ada@example.com', 'password' => $password]);
    $user->socialAccounts()->create(['provider' => 'github', 'provider_user_id' => '42']);

    socialSignIn(googleResponses())->assertRedirectContains('/connect-account');
    socialSignIn(githubResponses(), 'github')->assertRedirect('https://app.test/dashboard');

    $this->assertAuthenticatedAs($user, 'web');
    expect($user->socialAccounts()->count())->toBe(1);
})->with(['without a password' => [null], 'with a password' => ['password']]);

test('an ordinary password sign-in drops a pending provider', function () {
    $user = User::factory()->withoutTwoFactor()->create(['email' => 'ada@example.com']);

    socialSignIn(googleResponses());
    $this->postJson('/login', ['email' => 'ada@example.com', 'password' => 'password'])->assertOk();

    $this->assertAuthenticatedAs($user, 'web');
    expect(SocialAccount::query()->count())->toBe(0);
    $this->withHeader('Origin', 'https://app.test')->getJson('/api/auth/social')->assertJsonPath('pending_provider', null);
});

test('a two-factor challenge from another provider cannot link a pending one', function (array $order) {
    $user = User::factory()->create([
        'email' => 'ada@example.com',
        'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-1'])),
    ]);
    $user->socialAccounts()->create(['provider' => 'github', 'provider_user_id' => '42']);

    foreach ($order as $provider) {
        socialSignIn($provider === 'google' ? googleResponses() : githubResponses(), $provider);
    }
    $this->postJson('/two-factor-challenge', ['recovery_code' => 'recovery-1']);

    expect($user->socialAccounts()->count())->toBe(1);
})->with(['pending first' => [['google', 'github']], 'challenge first' => [['github', 'google']]]);

test('a signed-in user cannot switch accounts through a social sign-in', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    $state = startSocialLogin('google');
    $this->providerApi->append(...googleResponses());
    $this->postJson('/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

    $this->get("/auth/google/callback?code=code&state={$state}")->assertRedirect('https://app.test/dashboard');
    $this->get('/auth/google/redirect?redirect=/teams')->assertRedirect('https://app.test/teams');

    $this->assertAuthenticatedAs($user, 'web');
    expect(User::query()->count())->toBe(1);
});

test('signing in drops an earlier password confirmation', function () {
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
    socialSignIn(googleResponses());

    $this->postJson('/user/two-factor-authentication')->assertStatus(423);
    $this->withHeader('Origin', 'https://app.test')->deleteJson('/api/user/connected-accounts/google')->assertStatus(423);
});

test('a user without a password cannot connect or disconnect a provider', function () {
    $user = User::factory()->withoutTwoFactor()->create(['password' => null]);
    $user->socialAccounts()->create(['provider' => 'google', 'provider_user_id' => 'google-1']);

    $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
        ->withHeader('Origin', 'https://app.test');
    $this->deleteJson('/api/user/connected-accounts/google')->assertForbidden();
    $this->postJson('/api/user/connected-accounts/github')->assertForbidden();

    expect($user->socialAccounts()->count())->toBe(1);
});

test('an api token cannot connect or disconnect a provider', function () {
    $token = User::factory()->withoutTwoFactor()->create()->createToken('ci')->plainTextToken;

    $this->withToken($token)->deleteJson('/api/user/connected-accounts/google')->assertUnauthorized();
    $this->withToken($token)->postJson('/api/user/connected-accounts/google')->assertUnauthorized();
});

test('a callback must match the provider and state of the current attempt', function () {
    $googleState = startSocialLogin('google');
    $this->get("/auth/github/callback?code=code&state={$googleState}")
        ->assertRedirect('https://app.test/login?social_error=expired');

    $githubState = startSocialLogin('github');
    $this->get("/auth/google/callback?error=access_denied&state={$googleState}")
        ->assertRedirect('https://app.test/login?social_error=expired');

    $this->providerApi->append(...githubResponses());
    $this->get("/auth/github/callback?code=code&state={$githubState}")->assertRedirect('https://app.test/dashboard');
});

test('failures of the github email endpoint are not reported as a missing email', function (int $status, int $attempts, string $reason) {
    $responses = array_slice(githubResponses(), 0, 2);

    foreach (range(1, $attempts) as $ignored) {
        $responses[] = jsonResponse([], $status);
    }

    socialSignIn($responses, 'github')->assertRedirect("https://app.test/login?social_error={$reason}");
})->with(['client error' => [403, 1, 'failed'], 'persistent server error' => [503, 3, 'unavailable']]);

test('malformed provider replies do not create or link an account', function (string $provider, array $responses) {
    socialSignIn($responses, $provider)->assertRedirect('https://app.test/login?social_error=failed');

    $this->assertGuest('web');
    expect(User::query()->count())->toBe(0);
})->with([
    'google profile without an id' => ['google', fn () => googleResponses(['sub' => null])],
    'google reply that is not json' => ['google', fn () => [googleResponses()[0], new Response(200, [], '<html>')]],
    'github emails that are not json' => ['github', fn () => [...array_slice(githubResponses(), 0, 2), new Response(200, [], '<html>')]],
    'github emails that are not a list' => ['github', fn () => [...array_slice(githubResponses(), 0, 2), jsonResponse(['message' => 'Moved'])]],
]);

test('mock sign-in is unavailable outside local and testing environments', function () {
    config()->set('external_services.mode', 'mock');
    $this->app['env'] = 'staging';

    $this->getJson('/api/auth/social')->assertJsonPath('providers', []);
    $this->get('/auth/google/redirect')->assertNotFound();
    $this->get('/auth/google/callback')->assertNotFound();
});

test('a provider account that is already linked does not leave a new user behind', function () {
    $owner = User::factory()->create();
    $owner->socialAccounts()->create(['provider' => 'google', 'provider_user_id' => 'google-1']);

    expect(fn () => app(SocialLoginService::class)->createUser(
        new SocialIdentity(SocialProvider::Google, 'google-1', 'Ada', 'changed@example.com'),
    ))->toThrow(UniqueConstraintViolationException::class);

    expect(User::query()->count())->toBe(1);
});

test('the migration cannot be rolled back while accounts are linked', function () {
    User::factory()->create()->socialAccounts()->create(['provider' => 'google', 'provider_user_id' => 'google-1']);
    $migration = require database_path('migrations/2026_12_23_100000_create_social_accounts_table.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(SocialAccount::query()->count())->toBe(1);
});
