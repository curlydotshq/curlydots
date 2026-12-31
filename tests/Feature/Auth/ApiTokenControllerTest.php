<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('user can create api token with valid credentials', function () {
    $user = User::factory()->withoutTwoFactor()->create([
        'password' => Hash::make('secret-password'),
    ]);

    $response = $this->postJson('/api/tokens', [
        'email' => $user->email,
        'password' => 'secret-password',
        'device_name' => 'ci-agent',
        'abilities' => ['*'],
    ]);

    $response->assertStatus(201);
    $response->assertJsonStructure([
        'token',
        'token_type',
    ]);
});

test('invalid credentials are rejected when creating api token', function () {
    $user = User::factory()->create([
        'password' => Hash::make('secret-password'),
    ]);

    $response = $this->postJson('/api/tokens', [
        'email' => $user->email,
        'password' => 'wrong-password',
        'device_name' => 'ci-agent',
    ]);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['email']);
});

test('api token creation requires a valid code when two-factor authentication is enabled', function () {
    $google2fa = app(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['two_factor_secret' => encrypt($secret)]);
    $credentials = ['email' => $user->email, 'password' => 'password', 'device_name' => 'ci-agent'];

    $this->postJson('/api/tokens', $credentials)->assertJsonValidationErrors(['two_factor_code']);
    $this->postJson('/api/tokens', [...$credentials, 'two_factor_code' => 'abcdef'])
        ->assertJsonValidationErrors(['two_factor_code']);
    expect($user->tokens()->count())->toBe(0);

    $this->postJson('/api/tokens', [...$credentials, 'two_factor_code' => $google2fa->getCurrentOtp($secret)])
        ->assertCreated();
});

test('wrong two-factor codes are limited per user across network addresses', function () {
    $google2fa = app(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    [$user, $other] = User::factory()->count(2)->create(['two_factor_secret' => encrypt($secret)])->all();
    $requestToken = fn (User $user, int $address, ?string $code) => $this
        ->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$address}"])
        ->postJson('/api/tokens', ['email' => $user->email, 'password' => 'password', 'device_name' => 'ci-agent', 'two_factor_code' => $code]);

    $requestToken($user, 1, null)->assertUnprocessable();
    foreach (range(1, 5) as $address) {
        $requestToken($user, $address, 'abcdef')->assertUnprocessable();
    }
    $requestToken($user, 6, $google2fa->getCurrentOtp($secret))->assertTooManyRequests()->assertHeader('Retry-After');
    expect($user->tokens()->count())->toBe(0);

    $requestToken($other, 6, 'abcdef')->assertUnprocessable();

    $this->travel(61)->seconds();
    $requestToken($user, 7, $google2fa->getCurrentOtp($secret))->assertCreated();
});
