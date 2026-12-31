<?php

use App\Models\User;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('guest initiating cli pairing is redirected to login then forwarded to frontend pairing page after login', function () {
    $pairingCode = 'ABCDEFGH1234';
    $pairingPath = "/cli/pair?code={$pairingCode}";

    config()->set('app.frontend_url', 'https://frontend.curlydots.test');

    $guestResponse = $this->get($pairingPath);

    $guestResponse->assertRedirect(route('login'));
    $guestResponse->assertSessionHas('url.intended', url($pairingPath));

    $user = User::factory()->withoutTwoFactor()->create();

    $loginResponse = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $loginResponse->assertRedirect(url($pairingPath));

    $frontendRedirectResponse = $this
        ->actingAs($user)
        ->get($pairingPath);

    $frontendRedirectResponse->assertRedirect("https://frontend.curlydots.test/cli/pair?code={$pairingCode}");
});
