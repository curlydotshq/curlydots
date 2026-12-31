<?php

use App\Models\User;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

beforeEach(function (): void {
    $this->artisan('migrate:fresh', ['--no-interaction' => true])->assertExitCode(0);
});

afterEach(function (): void {
    RefreshDatabaseState::$migrated = false;
});

test('deleting a user revokes their cli credentials without deleting another users credentials', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $pairing = CliPairingSession::factory()->approved()->create(['user_id' => $user->id]);
    $token = CliToken::factory()->create(['user_id' => $user->id, 'issued_via_pairing_id' => $pairing->id]);
    $apiToken = CliToken::factory()->apiToken()->create(['user_id' => $user->id]);
    $otherToken = CliToken::factory()->create(['user_id' => $otherUser->id]);

    $user->delete();

    expect($pairing->fresh())->toBeNull()
        ->and($token->fresh())->toBeNull()
        ->and($apiToken->fresh())->toBeNull()
        ->and($otherToken->fresh())->not->toBeNull();
});

test('removing an expired pairing preserves an issued token', function (): void {
    $pairing = CliPairingSession::factory()->approved()->create();
    $token = CliToken::factory()->create(['user_id' => $pairing->user_id, 'issued_via_pairing_id' => $pairing->id]);

    $pairing->delete();

    expect($token->fresh())->not->toBeNull()
        ->and($token->fresh()->issued_via_pairing_id)->toBeNull();
});

test('credential constraint migration can be rolled back and applied to existing credentials', function (): void {
    $migration = require database_path('migrations/2026_11_04_100208_cascade_cli_credentials_on_user_deletion.php');
    $migration->down();
    $user = User::factory()->create();
    $pairing = CliPairingSession::factory()->approved()->create(['user_id' => $user->id]);
    $token = CliToken::factory()->create(['user_id' => $user->id, 'issued_via_pairing_id' => $pairing->id]);
    $migration->up();

    expect($token->fresh()->issued_via_pairing_id)->toBe($pairing->id);
    $user->delete();
    expect($token->fresh())->toBeNull()->and($pairing->fresh())->toBeNull();
});
