<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ApiUserProfileSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_update_their_username(): void
    {
        $user = User::factory()->create([
            'name' => 'Original Name',
        ]);

        $response = $this->actingAs($user)->patchJson('/api/user/profile/name', [
            'name' => 'Updated Name',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.name', 'Updated Name');
        $response->assertJsonPath('message', 'Username updated successfully.');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Updated Name',
        ]);
    }

    public function test_username_update_requires_authentication(): void
    {
        $response = $this->patchJson('/api/user/profile/name', [
            'name' => 'Updated Name',
        ]);

        $response->assertUnauthorized();
    }

    public function test_authenticated_user_can_update_their_email_with_current_password(): void
    {
        $user = User::factory()->create([
            'email' => 'old@example.com',
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($user)->patchJson('/api/user/profile/email', [
            'email' => 'new@example.com',
            'current_password' => 'password',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.email', 'new@example.com');
        $response->assertJsonPath('message', 'Email address updated successfully.');

        $updatedUser = $user->fresh();
        $this->assertSame('new@example.com', $updatedUser?->email);
        $this->assertNull($updatedUser?->email_verified_at);
    }

    public function test_hosted_email_change_sends_a_new_verification_link_only_for_a_new_address(): void
    {
        config()->set('billing.enabled', true);
        Notification::fake();
        $user = User::factory()->create(['email' => 'old@example.com']);
        $this->actingAs($user);

        $this->patchJson('/api/user/profile/email', ['email' => 'old@example.com', 'current_password' => 'password'])->assertOk();
        Notification::assertNothingSent();

        $this->patchJson('/api/user/profile/email', ['email' => 'new@example.com', 'current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('message', 'Email address updated. We sent a confirmation link to new@example.com.');
        Notification::assertSentTo($user, VerifyEmail::class, fn (VerifyEmail $notification, array $channels, User $notifiable): bool => $notifiable->email === 'new@example.com');
    }

    public function test_changed_email_stays_unverified_when_the_old_one_is_verified_during_the_request(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'old@example.com']);
        $this->actingAs($user);

        User::query()->whereKey($user->id)->update(['email_verified_at' => now()]);
        $this->patchJson('/api/user/profile/email', ['email' => 'new@example.com', 'current_password' => 'password'])
            ->assertOk();
        $this->assertSame(['new@example.com', null], [$user->fresh()?->email, $user->fresh()?->email_verified_at]);
    }

    public function test_verification_link_does_not_verify_an_email_changed_during_the_request(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'old@example.com']);
        $this->actingAs($user);
        User::query()->whereKey($user->id)->update(['email' => 'new@example.com']);

        $this->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1('old@example.com'),
        ]));

        $this->assertNull($user->fresh()?->email_verified_at);
    }

    public function test_email_update_requires_current_password(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->patchJson('/api/user/profile/email', [
            'email' => 'new@example.com',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['current_password']);
    }

    public function test_email_update_rejects_invalid_current_password(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->patchJson('/api/user/profile/email', [
            'email' => 'new@example.com',
            'current_password' => 'wrong-password',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['current_password']);
        $response->assertJsonPath('errors.current_password.0', 'Your current password is incorrect.');
    }

    public function test_email_update_requires_unique_email_address(): void
    {
        $user = User::factory()->create();
        User::factory()->create([
            'email' => 'taken@example.com',
        ]);

        $response = $this->actingAs($user)->patchJson('/api/user/profile/email', [
            'email' => 'taken@example.com',
            'current_password' => 'password',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['email']);
    }

    public function test_authenticated_user_can_update_their_password_with_current_password(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->putJson('/api/user/profile/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]);

        $response->assertOk();
        $response->assertJsonPath('message', 'Password updated successfully.');

        $updatedUser = $user->fresh();
        $this->assertNotNull($updatedUser);
        $this->assertTrue(Hash::check('new-password-123', (string) $updatedUser->password));
    }

    public function test_password_update_requires_current_password(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->putJson('/api/user/profile/password', [
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['current_password']);
    }

    public function test_password_update_rejects_invalid_current_password(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->putJson('/api/user/profile/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['current_password']);
        $response->assertJsonPath('errors.current_password.0', 'Your current password is incorrect.');
    }

    public function test_password_update_requires_matching_confirmation(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->putJson('/api/user/profile/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'different-password',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['password']);
    }

    public function test_legacy_web_settings_routes_are_removed_and_cannot_delete_accounts(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'web');

        $this->deleteJson('/settings/profile', ['password' => 'password'])->assertNotFound();
        $this->patchJson('/settings/profile', ['name' => 'Changed', 'email' => 'changed@example.com', 'current_password' => 'password'])->assertNotFound();
        $this->get('/settings/profile')->assertNotFound();
        $this->get('/settings')->assertNotFound();
        $this->get('/settings/password')->assertNotFound();
        $this->putJson('/settings/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertNotFound();
        $this->get('/settings/appearance')->assertNotFound();
        $this->get('/settings/two-factor')->assertNotFound();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }
}
