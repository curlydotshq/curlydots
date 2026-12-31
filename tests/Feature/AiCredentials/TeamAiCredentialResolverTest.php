<?php

use App\Models\Team;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\TeamAiProviderKeyStatus;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\TeamAiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const TEAM_KEY = 'sk-ant-api03-TEAMKEYa1b2c3d4e5f6g7h8i9j0k1l2m3';
const PLATFORM_KEY = 'sk-platform-key-of-the-installation-0000';

beforeEach(function () {
    useAiCredentialKeys();
    config([
        'ai_translation.provider' => 'openai',
        'prism.providers.openai.api_key' => PLATFORM_KEY,
        'prism.providers.openai.organization' => 'org-platform',
        'prism.providers.anthropic.api_key' => 'sk-ant-platform',
    ]);

    $this->team = Team::factory()->create();
    $this->resolver = app(AiCredentialResolver::class);
});

test('the team resolver is the bound resolver', function () {
    expect($this->resolver)->toBeInstanceOf(TeamAiCredentialResolver::class);
});

test('a team without its own key uses the platform key and the configured provider', function () {
    $credentials = $this->resolver->forTeam($this->team->id);

    expect($credentials->source)->toBe(AiCredentialSource::Platform)
        ->and($credentials->provider)->toBe('openai')
        ->and($credentials->apiKey())->toBe(PLATFORM_KEY);
});

test('a team with its own key uses that key and that provider, with none of the platform settings', function () {
    TeamAiProviderKey::factory()->for($this->team)->forProvider(AiKeyProvider::Anthropic)->withKey(TEAM_KEY)->create();

    $credentials = $this->resolver->forTeam($this->team->id);

    expect($credentials->source)->toBe(AiCredentialSource::Team)
        ->and($credentials->provider)->toBe('anthropic')
        ->and($credentials->teamId)->toBe($this->team->id)
        ->and($credentials->apiKey())->toBe(TEAM_KEY)
        ->and($credentials->providerConfig()['url'])->toBe('https://api.anthropic.com/v1')
        ->and(json_encode($credentials->providerConfig()))->not->toContain('platform');
});

test('one team\'s key is never handed to another team', function () {
    TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();
    $otherTeam = Team::factory()->create();

    expect($this->resolver->forTeam($otherTeam->id)->apiKey())->toBe(PLATFORM_KEY);
    expect(fn () => $this->resolver->forSource($otherTeam->id, AiCredentialSource::Team, 'openai'))
        ->toThrow(AiCredentialsUnavailableException::class);
});

test('a rejected team key stops the team instead of falling back to the platform key', function () {
    TeamAiProviderKey::factory()->for($this->team)->rejected()->create();

    expect(fn () => $this->resolver->forTeam($this->team->id))->toThrow(AiCredentialsUnavailableException::class)
        ->and(fn () => $this->resolver->forSource($this->team->id, AiCredentialSource::Team, 'openai'))->toThrow(AiCredentialsUnavailableException::class);
});

test('a team key that cannot be decrypted stops the team instead of falling back', function (Closure $breakIt) {
    $stored = TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();
    $breakIt($stored);

    try {
        $this->resolver->forTeam($this->team->id);
        $this->fail('The team must not get credentials.');
    } catch (AiCredentialsUnavailableException $exception) {
        expect($exception->getMessage())->not->toContain('TEAMKEY');
    }
})->with([
    'master key replaced without keeping the old one' => [fn () => useAiCredentialKeys()],
    'master key removed' => [fn () => config(['ai_credentials.master_key' => null])],
    'ciphertext copied in from another team' => [function (TeamAiProviderKey $stored) {
        $other = TeamAiProviderKey::factory()->withKey('sk-proj-another-teams-key-000000000000')->create();
        $stored->forceFill(['encrypted_key' => $other->encrypted_key])->save();
    }],
    'provider column changed to send the key elsewhere' => [fn (TeamAiProviderKey $stored) => $stored->forceFill(['provider' => AiKeyProvider::Gemini])->save()],
    'worker without the private key' => [function (TeamAiProviderKey $stored) {
        useAiCredentialKeys(sealed: true, canDecrypt: false);
        $stored->forceFill(['encrypted_key' => TeamAiProviderKey::factory()->for($stored->team)->withKey(TEAM_KEY)->make()->encrypted_key])->save();
    }],
]);

test('work that started on a team key keeps resolving that key', function () {
    $stored = TeamAiProviderKey::factory()->for($this->team)->forProvider(AiKeyProvider::Gemini)->withKey(TEAM_KEY)->create();

    $credentials = $this->resolver->forSource($this->team->id, AiCredentialSource::Team, 'gemini', $stored->version);

    expect($credentials->apiKey())->toBe(TEAM_KEY)
        ->and($credentials->source)->toBe(AiCredentialSource::Team)
        ->and($credentials->version)->toBe($stored->version);
});

test('credentials name the stored key they came from, and never the same name twice', function () {
    $first = TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();
    $firstVersion = $this->resolver->forTeam($this->team->id)->version;

    $first->delete();
    $second = TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();

    expect($firstVersion)->toBe($first->version)
        ->and($this->resolver->forTeam($this->team->id)->version)->toBe($second->version)
        ->and($second->version)->not->toBe($first->version)
        ->and($this->resolver->forTeam(Team::factory()->create()->id)->version)->toBeNull();
});

test('work that started on a team key stops when the key is gone or was replaced, even by a key for the same provider', function (?AiKeyProvider $nowStored, string $errorCode) {
    $original = TeamAiProviderKey::factory()->for($this->team)->forProvider(AiKeyProvider::OpenAI)->create();
    $original->delete();

    if ($nowStored !== null) {
        TeamAiProviderKey::factory()->for($this->team)->forProvider($nowStored)->create();
    }

    try {
        $this->resolver->forSource($this->team->id, AiCredentialSource::Team, 'openai', $original->version);
        $this->fail('The work continued on a key it did not start with.');
    } catch (AiCredentialsUnavailableException $exception) {
        expect($exception->errorCode)->toBe($errorCode);
    }
})->with([
    'key removed' => [null, 'key_removed'],
    'key replaced by one for another provider' => [AiKeyProvider::Anthropic, 'key_removed'],
    'key replaced by one for the same provider' => [AiKeyProvider::OpenAI, 'key_replaced'],
]);

test('work that does not know which key it started with gets no key', function () {
    TeamAiProviderKey::factory()->for($this->team)->forProvider(AiKeyProvider::OpenAI)->create();

    expect(fn () => $this->resolver->forSource($this->team->id, AiCredentialSource::Team, 'openai'))
        ->toThrow(AiCredentialsUnavailableException::class);
});

test('team work without a team is refused', function () {
    expect(fn () => $this->resolver->forSource(null, AiCredentialSource::Team, 'openai'))
        ->toThrow(AiCredentialsUnavailableException::class);
});

test('platform work keeps the platform key even when the team later stores its own', function () {
    TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();

    expect($this->resolver->forSource($this->team->id, AiCredentialSource::Platform, 'openai')->apiKey())->toBe(PLATFORM_KEY)
        ->and($this->resolver->forSource(null, AiCredentialSource::Platform, 'anthropic')->apiKey())->toBe('sk-ant-platform');
});

test('a rejection reported by the provider marks the key rejected and stops further use', function () {
    $stored = TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();

    $this->resolver->reportRejected($this->resolver->forTeam($this->team->id));

    expect($stored->refresh()->status)->toBe(TeamAiProviderKeyStatus::Rejected)
        ->and($stored->rejected_at)->not->toBeNull()
        ->and(fn () => $this->resolver->forTeam($this->team->id))->toThrow(AiCredentialsUnavailableException::class);
});

test('a late rejection of the previous key does not reject the key that replaced it', function () {
    TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();
    $old = $this->resolver->forTeam($this->team->id);

    TeamAiProviderKey::query()->delete();
    $replacement = TeamAiProviderKey::factory()->for($this->team)->withKey('sk-proj-the-replacement-key-1111111111')->create();

    $this->resolver->reportRejected($old);

    expect($replacement->refresh()->status)->toBe(TeamAiProviderKeyStatus::Active);
});

test('a rejection of the platform key or of another team changes nothing', function () {
    $stored = TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();
    $otherTeam = Team::factory()->create();

    $this->resolver->reportRejected(new AiProviderCredentials('openai', AiCredentialSource::Platform, PLATFORM_KEY));
    $this->resolver->reportRejected(new AiProviderCredentials('openai', AiCredentialSource::Team, TEAM_KEY, $otherTeam->id));
    $this->resolver->reportRejected(new AiProviderCredentials('gemini', AiCredentialSource::Team, TEAM_KEY, $this->team->id));
    $this->resolver->reportRejected(new AiProviderCredentials('openai', AiCredentialSource::Team, TEAM_KEY, $this->team->id, (string) Str::ulid()));

    expect($stored->refresh()->status)->toBe(TeamAiProviderKeyStatus::Active);
});

test('a batch that started on a replaced key cannot get the replacement, so its failures cannot reject the replacement', function () {
    $original = TeamAiProviderKey::factory()->for($this->team)->withKey(TEAM_KEY)->create();
    $original->delete();
    $replacement = TeamAiProviderKey::factory()->for($this->team)->withKey('sk-proj-the-replacement-key-1111111111')->create();

    expect(fn () => $this->resolver->forSource($this->team->id, AiCredentialSource::Team, 'openai', $original->version))
        ->toThrow(AiCredentialsUnavailableException::class)
        ->and($replacement->refresh()->status)->toBe(TeamAiProviderKeyStatus::Active);
});

test('using a key records when, at most once an hour', function () {
    $stored = TeamAiProviderKey::factory()->for($this->team)->create();
    expect($stored->last_used_at)->toBeNull();

    $this->freezeTime();
    $this->resolver->forTeam($this->team->id);
    $firstUse = $stored->refresh()->last_used_at;
    expect($firstUse->toIso8601String())->toBe(now()->toIso8601String());

    $this->travel(59)->minutes();
    $this->resolver->forTeam($this->team->id);
    expect($stored->refresh()->last_used_at->toIso8601String())->toBe($firstUse->toIso8601String());

    $this->travel(2)->minutes();
    $this->resolver->forTeam($this->team->id);
    expect($stored->refresh()->last_used_at->toIso8601String())->toBe(now()->toIso8601String());
});
