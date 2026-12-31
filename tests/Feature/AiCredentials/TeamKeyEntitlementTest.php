<?php

/*
| On the hosted version a team needs a plan that includes using its own key. These
| tests take the entitlement away and check three things: no key is stored, a
| stored key is not used and nothing runs on the platform's key in its place, and
| the owner can still remove the key.
*/

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\SelfHostedTeamKeyEntitlement;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const ENTITLEMENT_KEY = 'canary_entitlement_Vb6Nc3Hd5Jf0Zx81Kq7Lm2Pw9Tr4';
const ENTITLEMENT_PLATFORM_KEY = 'platform_key_a_team_without_the_plan_must_not_get';

beforeEach(function () {
    useAiCredentialKeys();
    config([
        'external_services.mode' => 'live',
        'ai_translation.provider' => 'openai',
        'prism.providers.openai.api_key' => ENTITLEMENT_PLATFORM_KEY,
    ]);
    Http::fake(['api.openai.com/*' => Http::response(['data' => []], 200)]);

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->owner = User::factory()->create();
    $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
});

/**
 * What the billing module binds on the hosted version, reduced to its answer.
 */
function entitleTeamsToOwnKeys(bool $entitled): void
{
    app()->instance(TeamKeyEntitlement::class, new class($entitled) implements TeamKeyEntitlement
    {
        public function __construct(private readonly bool $entitled) {}

        public function allows(Team $team): bool
        {
            return $this->entitled;
        }
    });
}

test('the default entitlement lets every team use its own key on a self-hosted installation', function (mixed $billingEnabled) {
    config(['billing.enabled' => $billingEnabled]);

    expect((new SelfHostedTeamKeyEntitlement)->allows($this->team))->toBeTrue();
})->with(['no billing configuration at all' => [null], 'billing disabled' => [false]]);

test('with billing enabled and only the default entitlement bound, no team may use its own key', function () {
    app()->bind(TeamKeyEntitlement::class, SelfHostedTeamKeyEntitlement::class);
    config(['billing.enabled' => true]);
    TeamAiProviderKey::factory()->for($this->team)->withKey(ENTITLEMENT_KEY)->create();

    expect(app(TeamKeyEntitlement::class)->allows($this->team))->toBeFalse()
        ->and(fn () => app(AiCredentialResolver::class)->forTeam($this->team->id))->toThrow(AiCredentialsUnavailableException::class);

    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => ENTITLEMENT_KEY])
        ->assertForbidden();
});

test('a team without the entitlement cannot store a key, and the key goes nowhere', function () {
    entitleTeamsToOwnKeys(false);

    $response = $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => ENTITLEMENT_KEY])
        ->assertForbidden();

    expect($response->getContent())->toContain('plan does not include')->not->toContain(ENTITLEMENT_KEY)
        ->and(TeamAiProviderKey::query()->count())->toBe(0);

    Http::assertNothingSent();

    $this->actingAs($this->owner)
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.entitled', false)
        ->assertJsonPath('data.available', true)
        ->assertJsonPath('data.key', null);
});

test('a team that loses the entitlement keeps its stored key, which is no longer used, and gets nothing on the platform key', function () {
    $stored = TeamAiProviderKey::factory()->for($this->team)->withKey(ENTITLEMENT_KEY)->create();
    entitleTeamsToOwnKeys(true);

    expect(app(AiCredentialResolver::class)->forTeam($this->team->id)->source)->toBe(AiCredentialSource::Team);

    $stored->forceFill(['last_used_at' => null])->saveQuietly();
    entitleTeamsToOwnKeys(false);

    try {
        app(AiCredentialResolver::class)->forTeam($this->team->id);
        $this->fail('The team got credentials.');
    } catch (AiCredentialsUnavailableException $exception) {
        expect($exception->errorCode)->toBe('plan_required')
            ->and($exception->getMessage())->not->toContain(ENTITLEMENT_KEY);
    }

    // The key was not even decrypted, and it is still there.
    expect($stored->refresh()->last_used_at)->toBeNull()
        ->and(TeamAiProviderKey::query()->count())->toBe(1);

    $this->actingAs($this->owner)
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.entitled', false)
        ->assertJsonPath('data.key.status', 'active');

    entitleTeamsToOwnKeys(true);

    expect(app(AiCredentialResolver::class)->forTeam($this->team->id)->apiKey())->toBe(ENTITLEMENT_KEY);
});

test('the owner can always remove the key, and only then does the team use the platform key', function () {
    TeamAiProviderKey::factory()->for($this->team)->withKey(ENTITLEMENT_KEY)->create();
    entitleTeamsToOwnKeys(false);

    $this->actingAs($this->owner)
        ->deleteJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.key', null)
        ->assertJsonPath('message', 'The key was removed.');

    $credentials = app(AiCredentialResolver::class)->forTeam($this->team->id);

    expect(TeamAiProviderKey::query()->count())->toBe(0)
        ->and($credentials->source)->toBe(AiCredentialSource::Platform)
        ->and($credentials->apiKey())->toBe(ENTITLEMENT_PLATFORM_KEY);
});

test('teams without a stored key are not asked about the entitlement at all', function () {
    entitleTeamsToOwnKeys(false);

    expect(app(AiCredentialResolver::class)->forTeam($this->team->id)->source)->toBe(AiCredentialSource::Platform);
});

test('work that already runs on the key may finish after the entitlement is lost', function () {
    $stored = TeamAiProviderKey::factory()->for($this->team)->forProvider(AiKeyProvider::OpenAI)->withKey(ENTITLEMENT_KEY)->create();
    entitleTeamsToOwnKeys(false);

    $credentials = app(AiCredentialResolver::class)->forSource($this->team->id, AiCredentialSource::Team, 'openai', $stored->version);

    expect($credentials->apiKey())->toBe(ENTITLEMENT_KEY);
});
