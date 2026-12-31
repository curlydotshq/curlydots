<?php

use App\Models\User;
use Database\Seeders\LocalDevelopmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('users are not superadmins by default and the flag is cast to a boolean', function () {
    $ordinary = User::factory()->create();
    $superadmin = User::factory()->superadmin()->create();

    expect($ordinary->fresh()->is_superadmin)->toBeFalse();
    expect($ordinary->isSuperadmin())->toBeFalse();
    expect($superadmin->fresh()->is_superadmin)->toBeTrue();
    expect($superadmin->fresh()->isSuperadmin())->toBeTrue();

    $this->assertDatabaseHas('users', ['id' => $ordinary->id, 'is_superadmin' => false]);
});

test('a user without the loaded flag is never treated as superadmin', function () {
    $superadmin = User::factory()->superadmin()->create();

    $partial = User::query()->select(['id', 'name', 'email'])->findOrFail($superadmin->id);

    expect($partial->isSuperadmin())->toBeFalse();
    expect((new User)->isSuperadmin())->toBeFalse();
});

test('the superadmin flag cannot be mass assigned', function () {
    expect((new User)->isFillable('is_superadmin'))->toBeFalse();

    $user = User::create([
        'name' => 'Mass Assigned',
        'email' => 'mass-assigned@example.com',
        'password' => 'password',
        'is_superadmin' => true,
    ]);

    expect($user->fresh()->is_superadmin)->toBeFalse();
});

test('registration ignores a submitted superadmin flag', function () {
    $this->postJson('/register', [
        'name' => 'New Person',
        'email' => 'new-person@example.com',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
        'is_superadmin' => true,
    ])->assertSuccessful();

    expect(User::query()->where('email', 'new-person@example.com')->firstOrFail()->is_superadmin)->toBeFalse();
});

test('profile updates ignore a submitted superadmin flag', function () {
    $user = User::factory()->create(['email' => 'old@example.com']);

    $this->actingAs($user)->patchJson('/api/user/profile/name', [
        'name' => 'Renamed',
        'is_superadmin' => true,
    ])->assertOk()->assertJsonPath('data.is_superadmin', false);

    $this->actingAs($user)->patchJson('/api/user/profile/email', [
        'email' => 'new@example.com',
        'current_password' => 'password',
        'is_superadmin' => true,
    ])->assertOk()->assertJsonPath('data.is_superadmin', false);

    expect($user->fresh()->is_superadmin)->toBeFalse();
});

test('the authenticated user payload exposes the flag as a boolean', function () {
    $ordinary = User::factory()->create();
    $superadmin = User::factory()->superadmin()->create();

    $this->actingAs($ordinary, 'sanctum')->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('is_superadmin', false);

    $this->actingAs($superadmin, 'sanctum')->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('is_superadmin', true);
});

test('the local seeder only grants the flag in local and testing environments', function () {
    $user = User::factory()->create(['email' => 'local@curlydots.com']);
    $seeder = new LocalDevelopmentSeeder;

    app()->detectEnvironment(fn (): string => 'production');
    $seeder->grantLocalSuperadmin($user);
    expect($user->fresh()->is_superadmin)->toBeFalse();

    app()->detectEnvironment(fn (): string => 'staging');
    $seeder->grantLocalSuperadmin($user);
    expect($user->fresh()->is_superadmin)->toBeFalse();

    app()->detectEnvironment(fn (): string => 'testing');
    $seeder->grantLocalSuperadmin($user);
    expect($user->fresh()->is_superadmin)->toBeTrue();
});
