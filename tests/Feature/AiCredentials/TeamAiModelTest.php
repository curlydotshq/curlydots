<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\TeamAiProviderKeyStatus;
use App\Modules\AiCredentials\Jobs\ChangeVaultCredential;
use App\Modules\AiCredentials\Jobs\FetchTeamAiModelsJob;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\ProviderModelClient;
use App\Modules\AiCredentials\Services\TeamAiKeyVault;
use App\Modules\AiCredentials\Support\SecretString;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Exceptions\MissingAiPriceException;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Services\AiTranslationClient;
use App\Modules\Translations\Services\AiTranslationRequestFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

const MODELS_PATH = '/api/teams/acme/ai-provider-key/models';
const MODEL_PATH = '/api/teams/acme/ai-provider-key/model';

beforeEach(function () {
    useAiCredentialKeys();
    Http::preventStrayRequests();
    Sleep::fake();

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->owner = User::factory()->create();
    $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
    $this->actingAs($this->owner);
});

function anthropicModel(string $id, array $overrides = []): array
{
    return array_replace_recursive([
        'id' => $id,
        'display_name' => "Name of {$id}",
        'max_tokens' => 64000,
        'capabilities' => ['structured_outputs' => ['supported' => true], 'batch' => ['supported' => true]],
    ], $overrides);
}

test('the web process leaves the lookup to the key worker queue and starts it once', function () {
    config(['ai_credentials.worker.queue' => 'ai-keys']);
    Queue::fake();
    TeamAiProviderKey::factory()->for($this->team)->create();

    $this->getJson(MODELS_PATH)->assertOk()->assertExactJson(['status' => 'pending', 'models' => []]);
    $this->getJson(MODELS_PATH)->assertOk()->assertJsonPath('status', 'pending');

    Queue::assertPushedOn('ai-keys', FetchTeamAiModelsJob::class);
    Queue::assertPushed(FetchTeamAiModelsJob::class, 1);
    Http::assertNothingSent();
});

test('a lookup wakes a hibernating key worker', function () {
    config([
        'queue.default' => 'database',
        'ai_credentials.worker.queue' => 'ai-keys',
        'ai_credentials.worker.wake_url' => 'https://worker.example.test/wake',
        'ai_credentials.worker.wake_secret' => str_repeat('a', 64),
    ]);
    Http::fake(['https://worker.example.test/wake' => Http::response('', 204)]);
    TeamAiProviderKey::factory()->for($this->team)->create();

    $this->getJson(MODELS_PATH)->assertOk()->assertJsonPath('status', 'pending');
    $this->getJson(MODELS_PATH)->assertOk()->assertJsonPath('status', 'pending');

    Http::assertSentCount(1);
    $this->assertDatabaseHas('jobs', ['queue' => 'ai-keys']);
});

test('the owner picks a model from the provider list and every new request uses it', function () {
    config(['external_services.mode' => 'live']);
    Exceptions::fake();
    $key = TeamAiProviderKey::factory()->for($this->team)->forProvider(AiKeyProvider::Anthropic)->withKey('sk-ant-models-canary-0000000000')->create();
    Http::fake([
        'api.anthropic.com/v1/models*' => Http::response(['data' => [
            anthropicModel('claude-new-9'),
            anthropicModel('claude-sonnet-5-5'),
        ]]),
        'api.anthropic.com/v1/messages' => Http::response([
            'id' => 'msg_1', 'model' => 'claude-new-9', 'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => json_encode(['translated_value' => 'Hallo', 'question' => null])]],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]),
    ]);

    $this->getJson(MODELS_PATH)->assertOk()->assertExactJson(['status' => 'ready', 'models' => [
        ['id' => 'claude-new-9', 'label' => 'Name of claude-new-9 (claude-new-9)', 'has_price' => false],
        ['id' => 'claude-sonnet-5-5', 'label' => 'Name of claude-sonnet-5-5 (claude-sonnet-5-5)', 'has_price' => true],
    ]]);
    $this->putJson(MODEL_PATH, ['model' => 'claude-new-9'])->assertOk()
        ->assertJsonPath('data.key.model', 'claude-new-9')
        ->assertJsonPath('data.key.default_model', 'claude-sonnet-5-5');

    app(AiTranslationClient::class)->translate('Translate', new AiUsageContext($this->team->id));

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.anthropic.com/v1/models?limit=1000'
        && $request->hasHeader('x-api-key', 'sk-ant-models-canary-0000000000'));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.anthropic.com/v1/messages' && $request['model'] === 'claude-new-9');
    expect(AiUsageRecord::query()->sole()->model)->toBe('claude-new-9');
    Exceptions::assertNotReported(MissingAiPriceException::class);

    $this->putJson(MODEL_PATH, ['model' => null])->assertOk()->assertJsonPath('data.key.model', null);
    expect(app(AiTranslationRequestFactory::class)->model(app(AiCredentialResolver::class)->forTeam($this->team->id)))->toBe('claude-sonnet-5-5')
        ->and($key->refresh()->status)->toBe(TeamAiProviderKeyStatus::Active);
});

test('only models that can run our requests are offered', function (AiKeyProvider $provider, array $body, array $expected) {
    config(['external_services.mode' => 'live']);
    TeamAiProviderKey::factory()->for($this->team)->forProvider($provider)->create();
    Http::fake(['*' => Http::response($body)]);

    expect($this->getJson(MODELS_PATH)->assertOk()->assertJsonPath('status', 'ready')->json('models.*.id'))->toBe($expected);
})->with([
    'OpenAI: general reasoning models, newest first' => [AiKeyProvider::OpenAI, ['data' => array_map(
        fn (string $id, int $created): array => ['id' => $id, 'created' => $created],
        ['gpt-5.4-mini', 'gpt-6.3-astra', 'o3', 'gpt-4o', 'gpt-5-chat-latest', 'gpt-5.2-pro-2025-12-11', 'gpt-audio-1.5', 'gpt-5-search-api', 'text-embedding-3-large', 'gpt-image-1', 'gpt-6/../x'],
        [5, 9, 1, 2, 3, 4, 6, 7, 8, 10, 11],
    )], ['gpt-6.3-astra', 'gpt-5.4-mini', 'o3']],
    'Anthropic: by declared capabilities' => [AiKeyProvider::Anthropic, ['data' => [
        anthropicModel('claude-good'),
        anthropicModel('claude-unknown', ['capabilities' => null, 'max_tokens' => null]),
        anthropicModel('claude-no-schema', ['capabilities' => ['structured_outputs' => ['supported' => false]]]),
        anthropicModel('claude-no-batch', ['capabilities' => ['batch' => ['supported' => false]]]),
        anthropicModel('claude-short', ['max_tokens' => 63999]),
        anthropicModel('claude-limit', ['max_tokens' => 64000]),
    ]], ['claude-good', 'claude-unknown', 'claude-limit']],
    'Gemini: by generation methods' => [AiKeyProvider::Gemini, ['models' => array_map(
        fn (array $model): array => ['name' => "models/{$model[0]}", 'displayName' => $model[0], 'supportedGenerationMethods' => $model[1], 'outputTokenLimit' => $model[2]],
        [
            ['gemini-3.5-flash', ['generateContent', 'countTokens', 'batchGenerateContent'], 65536],
            ['gemini-embedding-1', ['embedContent'], 1],
            ['gemini-3.5-flash-image', ['generateContent', 'batchGenerateContent'], 32768],
            ['gemini-no-batch', ['generateContent'], 65536],
            ['gemini-2.0-flash', ['generateContent', 'batchGenerateContent'], 8192],
            ['gemma-4', ['generateContent', 'batchGenerateContent'], 65536],
        ],
    )], ['gemini-3.5-flash']],
]);

test('a provider that refuses the lookup is not retried, and a later request asks again', function () {
    config(['external_services.mode' => 'live']);
    TeamAiProviderKey::factory()->for($this->team)->create();
    Http::fakeSequence()->push(['error' => 'secret'], 429)->push(['data' => [['id' => 'gpt-6-luna', 'created' => 1]]]);

    $this->getJson(MODELS_PATH)->assertOk()->assertExactJson(['status' => 'failed', 'models' => []]);
    Http::assertSentCount(1);
    $this->getJson(MODELS_PATH)->assertOk()->assertJsonPath('models.0.id', 'gpt-6-luna');
});

test('a key the provider no longer accepts is marked as rejected', function () {
    config(['external_services.mode' => 'live']);
    $key = TeamAiProviderKey::factory()->for($this->team)->create();
    Http::fake(['*' => Http::response([], 401)]);

    $this->getJson(MODELS_PATH)->assertJsonPath('status', 'failed');

    expect($key->refresh()->status)->toBe(TeamAiProviderKeyStatus::Rejected);
    $this->getJson(MODELS_PATH)->assertConflict();
});

test('server errors are retried with backoff before the lookup fails', function () {
    config(['external_services.mode' => 'live']);
    TeamAiProviderKey::factory()->for($this->team)->create();
    $credentials = app(AiCredentialResolver::class)->forTeam($this->team->id);
    Http::fakeSequence()->push([], 500)->push([], 503)->push(['data' => [['id' => 'gpt-6-luna']]])->whenEmpty(Http::response([], 502));

    expect(app(ProviderModelClient::class)->list($credentials))->toBe([['id' => 'gpt-6-luna', 'label' => 'gpt-6-luna']]);
    Http::assertSentCount(3);
    Sleep::assertSleptTimes(2);
    expect(fn () => app(ProviderModelClient::class)->list($credentials))->toThrow(AiProviderRequestException::class);
    Http::assertSentCount(6);
});

test('a model outside the current list is refused', function () {
    TeamAiProviderKey::factory()->for($this->team)->create();

    $this->putJson(MODEL_PATH, ['model' => 'gpt-6-luna'])->assertJsonValidationErrors('model');
    $this->getJson(MODELS_PATH)->assertJsonPath('status', 'ready');
    $this->putJson(MODEL_PATH, ['model' => 'claude-opus-5-5'])->assertJsonValidationErrors('model');
    $this->putJson(MODEL_PATH, [])->assertJsonValidationErrors('model');
    $this->putJson(MODEL_PATH, ['model' => 'gpt-6-luna'])->assertOk();
});

test('only the owner of a team whose key is in use can list or choose models', function () {
    $this->getJson(MODELS_PATH)->assertNotFound();
    $this->putJson(MODEL_PATH, ['model' => null])->assertNotFound();

    TeamAiProviderKey::factory()->for($this->team)->create();
    $admin = User::factory()->create();
    $this->team->users()->attach($admin->id, ['role' => 'admin']);
    $this->actingAs($admin);
    $this->getJson(MODELS_PATH)->assertForbidden();
    $this->putJson(MODEL_PATH, ['model' => null])->assertForbidden();

});

test('a team whose plan does not include its own key can neither list nor choose models', function () {
    TeamAiProviderKey::factory()->for($this->team)->create(['model' => 'gpt-6-luna']);
    $this->mock(TeamKeyEntitlement::class)->shouldReceive('allows')->andReturnFalse();

    $this->getJson(MODELS_PATH)->assertForbidden();
    $this->putJson(MODEL_PATH, ['model' => null])->assertForbidden();

    expect(TeamAiProviderKey::query()->sole()->model)->toBe('gpt-6-luna');
});

test('a replacement key keeps the model only for the same provider', function (AiKeyProvider $replacement, ?string $expected) {
    TeamAiProviderKey::factory()->for($this->team)->create(['model' => 'gpt-6-luna']);

    app(TeamAiKeyVault::class)->store($this->team, $this->owner, $replacement, new SecretString('replacement-key-000000000000'));

    expect(TeamAiProviderKey::query()->sole()->model)->toBe($expected);
})->with([[AiKeyProvider::OpenAI, 'gpt-6-luna'], [AiKeyProvider::Gemini, null]]);

test('with the private vault, the lookup goes through it and a rotated key keeps the model', function () {
    config([
        'queue.default' => 'redis',
        'ai_credentials.worker.queue' => 'vault-test',
        'ai_credentials.process_role' => 'worker',
        'ai_credentials.vault.enabled' => true,
        'ai_credentials.vault.url' => 'https://vault.test',
        'ai_credentials.vault.ca' => __FILE__,
        'ai_credentials.vault.cert' => __DIR__.'/TeamAiCredentialResolverTest.php',
        'ai_credentials.vault.key' => __DIR__.'/TeamKeyPipelineLeakTest.php',
    ]);
    Queue::fake();
    $deployment = $this->partialMock(KeyDeployment::class);
    $deployment->shouldReceive('canStoreKeys', 'canUseKeys')->andReturnTrue();
    $key = TeamAiProviderKey::factory()->for($this->team)->forProvider(AiKeyProvider::Gemini)->create(['encrypted_key' => null, 'model' => 'gemini-3.5-flash']);
    Http::fake([
        'vault.test/v1beta/models*' => Http::response(['models' => [[
            'name' => 'models/gemini-3.5-flash', 'displayName' => 'Gemini 3.5 Flash', 'supportedGenerationMethods' => ['generateContent', 'batchGenerateContent'],
        ]]]),
        'vault.test/credentials' => Http::response(['status' => 'succeeded', 'hint' => 'a123']),
    ]);

    $this->getJson(MODELS_PATH)->assertJsonPath('status', 'pending');
    app()->call([Queue::pushed(FetchTeamAiModelsJob::class)->sole(), 'handle']);
    $this->getJson(MODELS_PATH)->assertJsonPath('models.0.id', 'gemini-3.5-flash');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://vault.test/v1beta/models?pageSize=1000'
        && $request->hasHeader('X-Vault-Credential', $key->version) && ! $request->hasHeader('x-goog-api-key'));

    ChangeVaultCredential::enqueue($this->team, $this->owner, AiKeyProvider::Gemini, 'envelope');
    app()->call([Queue::pushed(ChangeVaultCredential::class)->sole(), 'handle']);
    expect(TeamAiProviderKey::query()->sole())->version->not->toBe($key->version)->model->toBe('gemini-3.5-flash');
});
