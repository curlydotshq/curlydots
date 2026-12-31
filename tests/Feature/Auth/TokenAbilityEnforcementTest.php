<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Middleware\RequireBrowserSession;
use App\Modules\Auth\Middleware\EnsureTokenAbility;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Teams\Models\TeamInvitation;
use App\Modules\Teams\Services\TeamInvitationService;
use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Mail::fake();
    Notification::fake();
    $this->team = Team::factory()->create();
    $this->user = User::factory()->withoutTwoFactor()->asTeamOwner($this->team)->create();
    $this->project = Project::factory()->for($this->team)->create();
    app(ProjectSettingsService::class)->saveForProject($this->project,
        new ProjectSettingsData('en', ['de'], [], 'Be clear', 'Editor', 'json', 'preserve'));
    $this->key = TranslationKey::factory()->for($this->project)->create();
    $this->teamUrl = "/api/teams/{$this->team->slug}";
    $this->settingsUrl = "{$this->teamUrl}/projects/{$this->project->slug}/settings";
    $this->translationsUrl = "{$this->teamUrl}/projects/{$this->project->slug}/translations";
    $this->uploadUrl = "/api/projects/{$this->project->public_id}/translation-keys";
    $this->settings = [
        'default_language' => language_token('en'), 'translated_languages' => [language_token('de')],
        'target_language_rules' => [], 'translation_rules' => 'Changed', 'translation_context' => 'Editor',
        'cdn_output_format' => 'json',
    ];
    $this->values = ['translations' => [
        ['language_code' => language_token('en'), 'value' => 'Updated', 'expected_version' => 0],
    ]];
    $this->upload = ['entries' => [['translationKey' => 'uploaded', 'sourceValue' => 'Hello', 'sourceLanguage' => 'en', 'codeContext' => []]]];
    $this->useToken = fn (array $abilities) => $this->withToken($this->user->createToken('integration', $abilities)->plainTextToken);
});

test('a token cannot create or manage CLI credentials, whatever its abilities are', function (array $abilities): void {
    $existing = CliToken::factory()->create([
        'type' => CliToken::TYPE_API_TOKEN, 'user_id' => $this->user->id,
        'team_id' => $this->team->id, 'project_id' => null, 'deactivated_at' => now(),
    ]);
    ($this->useToken)($abilities);

    $this->getJson('/api/cli/api-tokens')->assertForbidden();
    $this->postJson('/api/cli/api-tokens', ['name' => 'Escalated', 'team_id' => $this->team->public_id])->assertForbidden();
    $this->patchJson("/api/cli/api-tokens/{$existing->public_id}/reactivate")->assertForbidden();
    $this->patchJson("/api/cli/api-tokens/{$existing->public_id}/revoke")->assertForbidden();
    $this->deleteJson("/api/cli/api-tokens/{$existing->public_id}")->assertForbidden();

    expect(CliToken::query()->sole()->deactivated_at)->not->toBeNull();
})->with([
    'read-only' => [['mcp:read']],
    'MCP write' => [['mcp:read', 'mcp:write']],
    'every ability' => [['*']],
    'no abilities' => [[]],
]);

test('a token cannot approve a CLI pairing, whatever its abilities are', function (array $abilities): void {
    $code = 'ABCDEFGH1234';
    $session = CliPairingSession::factory()->create([
        'pairing_code_hash' => CliPairingSession::pairingCodeHash($code),
        'status' => CliPairingSession::STATUS_PENDING, 'expires_at' => now()->addMinutes(5),
    ]);
    ($this->useToken)($abilities);

    $this->postJson('/api/cli/pair/decision', [
        'code' => $code, 'decision' => 'approve', 'team_id' => $this->team->public_id,
    ])->assertForbidden();

    expect($session->refresh()->status)->toBe(CliPairingSession::STATUS_PENDING)
        ->and(CliToken::query()->exists())->toBeFalse();
})->with(['read-only' => [['mcp:read']], 'every ability' => [['*']]]);

test('a token cannot change sign-in details, whatever its abilities are', function (array $abilities): void {
    $before = $this->user->fresh()->only(['email', 'password']);
    ($this->useToken)($abilities);

    $this->patchJson('/api/user/profile/email', ['email' => 'attacker@example.com', 'current_password' => 'password'])->assertForbidden();
    $this->putJson('/api/user/profile/password', [
        'current_password' => 'password', 'password' => 'New-password-1!', 'password_confirmation' => 'New-password-1!',
    ])->assertForbidden();
    $this->postJson('/api/user/password-setup-link')->assertForbidden();
    $this->deleteJson('/api/user/two-factor-setup')->assertForbidden();

    expect($this->user->fresh()->only(['email', 'password']))->toBe($before);
    Notification::assertNothingSent();
})->with(['read-only' => [['mcp:read']], 'every ability' => [['*']]]);

test('a read-only token reads projects and translations but changes nothing', function (): void {
    ($this->useToken)(['mcp:read']);

    foreach (['/api/user', '/api/teams', '/api/dashboard', "{$this->teamUrl}/projects", $this->settingsUrl,
        $this->translationsUrl, "{$this->translationsUrl}/{$this->key->public_id}", $this->uploadUrl] as $url) {
        $this->getJson($url)->assertOk();
    }

    $this->putJson($this->settingsUrl, $this->settings)->assertForbidden()
        ->assertJsonPath('message', 'This token requires mcp:write.');
    $this->postJson("{$this->teamUrl}/projects", ['name' => 'New'])->assertForbidden();
    $this->postJson($this->uploadUrl, $this->upload)->assertForbidden();
    $this->postJson("{$this->translationsUrl}/{$this->key->public_id}/values", $this->values)->assertForbidden();

    expect(app(ProjectSettingsService::class)->getForProject($this->project)->translation_rules)->toBe('Be clear')
        ->and($this->team->projects()->count())->toBe(1)
        ->and($this->project->translationKeys()->count())->toBe(1);
    $this->assertDatabaseCount('translation_values', 0);
    Queue::assertNothingPushed();
});

test('every REST route that accepts personal access tokens restricts them', function (): void {
    $unrestricted = collect(Route::getRoutes()->getRoutes())
        ->filter(function (RegisteredRoute $route): bool {
            $middleware = collect(app('router')->gatherRouteMiddleware($route))->filter(fn ($name): bool => is_string($name));

            return str_starts_with($route->uri(), 'api/')
                && $middleware->contains(fn (string $name): bool => preg_match('/[:,]sanctum$/', $name) === 1)
                && ! $middleware->contains(fn (string $name): bool => str_starts_with($name, EnsureTokenAbility::class)
                    || $name === RequireBrowserSession::class);
        })
        ->map(fn (RegisteredRoute $route): string => $route->uri())->values()->all();

    expect($unrestricted)->toBe(['api/tokens/current']);
});

test('a project token cannot administer teams or obtain invitation secrets', function (array $abilities): void {
    $member = User::factory()->create();
    $this->team->users()->attach($member, ['role' => 'member']);
    $otherTeam = Team::factory()->create();
    $invitation = app(TeamInvitationService::class)->createInvitation($otherTeam, User::factory()->asTeamOwner($otherTeam)->create(), $this->user->email, 'admin');
    $storedInvitation = $invitation->fresh()->getRawOriginal();
    ($this->useToken)($abilities);

    $this->getJson('/api/invitations/pending')->assertForbidden();
    $this->postJson("/api/invitations/{$invitation->uuid}/accept", ['token' => 'x'])->assertForbidden();
    $this->postJson("/api/invitations/{$invitation->uuid}/deny", ['token' => 'x'])->assertForbidden();
    $this->postJson('/api/teams', ['name' => 'New team'])->assertForbidden();
    $this->patchJson('/api/user/profile/name', ['name' => 'Renamed'])->assertForbidden();
    $this->postJson("{$this->teamUrl}/members/invitations", ['email' => 'attacker@example.com', 'role' => 'admin'])->assertForbidden();
    $this->patchJson("{$this->teamUrl}/members/{$member->public_id}/role", ['role' => 'admin'])->assertForbidden();
    $this->deleteJson("{$this->teamUrl}/members/{$member->public_id}")->assertForbidden();

    expect(TeamInvitation::query()->sole()->getRawOriginal())->toBe($storedInvitation)
        ->and($this->team->users()->whereKey($member->id)->sole()->pivot->role)->toBe('member');
})->with(['read-only' => [['mcp:read']], 'MCP write' => [['mcp:read', 'mcp:write']]]);

test('tokens with write authority keep changing projects and translations', function (array $abilities): void {
    ($this->useToken)($abilities);

    $this->putJson($this->settingsUrl, $this->settings)->assertOk();
    $this->postJson($this->uploadUrl, $this->upload)->assertOk();
    $this->postJson("{$this->translationsUrl}/{$this->key->public_id}/values", $this->values)->assertOk();
})->with(['MCP write' => [['mcp:write']], 'every ability' => [['*']]]);

test('a token with every ability keeps administering teams', function (): void {
    ($this->useToken)(['*']);

    $this->postJson('/api/teams', ['name' => 'New team'])->assertCreated();
    $this->postJson("{$this->teamUrl}/members/invitations", ['email' => 'new@example.com', 'role' => 'member'])->assertSuccessful();
    $this->getJson('/api/invitations/pending')->assertOk();
});

test('a token with translation scopes reaches translations only as far as its scope', function (): void {
    ($this->useToken)(['translations:read']);
    $this->getJson($this->translationsUrl)->assertOk();
    $this->postJson($this->uploadUrl, $this->upload)->assertForbidden();

    app('auth')->forgetGuards();
    ($this->useToken)(['translations:write']);
    $this->getJson($this->uploadUrl)->assertOk();
    $this->postJson($this->uploadUrl, $this->upload)->assertOk();
    $this->putJson($this->settingsUrl, $this->settings)->assertForbidden();
});

test('a token without the read ability cannot read', function (): void {
    ($this->useToken)(['mcp:write']);

    $this->getJson('/api/user')->assertForbidden();
    $this->getJson($this->settingsUrl)->assertForbidden()->assertJsonPath('message', 'This token requires mcp:read.');
    $this->getJson($this->translationsUrl)->assertForbidden();
});

test('a read-only token can still revoke itself', function (): void {
    ($this->useToken)(['mcp:read']);

    $this->deleteJson('/api/tokens/current')->assertNoContent();

    expect($this->user->tokens()->exists())->toBeFalse();
});

test('a browser session creates and manages CLI credentials and settings', function (): void {
    $this->post(route('login.store'), ['email' => $this->user->email, 'password' => 'password'])->assertRedirect();
    app('auth')->forgetGuards();
    $this->withHeader('Origin', 'http://curlydots.com');

    $tokenId = $this->postJson('/api/cli/api-tokens', ['name' => 'CI', 'team_id' => $this->team->public_id])
        ->assertSuccessful()->json('token_id');
    $this->patchJson("/api/cli/api-tokens/{$tokenId}/revoke")->assertOk();
    $this->putJson($this->settingsUrl, $this->settings)->assertOk();
    $this->getJson('/api/invitations/pending')->assertOk();
});
