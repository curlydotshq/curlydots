<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->secret = app(Google2FA::class)->generateSecretKey();
    $this->twoFactorUser = User::factory()->create([
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['first-code', 'second-code'])),
    ]);
});

test('password sign-in needs a two-factor code before it starts a session', function () {
    $this->postJson('/login', ['email' => $this->twoFactorUser->email, 'password' => 'password'])
        ->assertOk()
        ->assertJson(['two_factor' => true]);
    $this->assertGuest('web');

    $this->postJson('/two-factor-challenge', ['code' => 'abcdef'])->assertUnprocessable();
    $this->assertGuest('web');

    $this->postJson('/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($this->secret)])
        ->assertNoContent();
    $this->assertAuthenticatedAs($this->twoFactorUser, 'web');
});

test('a recovery code works only once', function () {
    $credentials = ['email' => $this->twoFactorUser->email, 'password' => 'password'];

    $this->postJson('/login', $credentials);
    $this->postJson('/two-factor-challenge', ['recovery_code' => 'first-code'])->assertNoContent();
    $this->postJson('/logout');

    $this->postJson('/login', $credentials);
    $this->postJson('/two-factor-challenge', ['recovery_code' => 'first-code'])->assertUnprocessable();
    $this->assertGuest('web');
});

test('an unfinished two-factor setup does not block sign-in', function () {
    $this->twoFactorUser->forceFill(['two_factor_confirmed_at' => null])->save();

    $this->postJson('/login', ['email' => $this->twoFactorUser->email, 'password' => 'password'])
        ->assertJson(['two_factor' => false]);
    $this->assertAuthenticatedAs($this->twoFactorUser, 'web');
});

test('discarding a setup removes an unconfirmed secret but keeps a confirmed one', function () {
    $this->actingAs($this->twoFactorUser);

    $this->deleteJson('/api/user/two-factor-setup')->assertNoContent();
    expect($this->twoFactorUser->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();

    $this->twoFactorUser->forceFill(['two_factor_confirmed_at' => null])->save();
    $this->deleteJson('/api/user/two-factor-setup')->assertNoContent();
    expect($this->twoFactorUser->fresh()->two_factor_secret)->toBeNull();
});
