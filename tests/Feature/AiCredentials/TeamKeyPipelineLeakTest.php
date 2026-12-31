<?php

/*
| A team's key (the canary) is sent through the real translation pipeline: standard
| requests through Prism and batch requests through the three batch gateways. The
| provider is faked at the HTTP layer, so every outgoing request can be inspected.
*/

use App\Models\Project;
use App\Models\Team;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\TeamAiProviderKeyStatus;
use App\Modules\AiCredentials\Exceptions\UntrustedProviderHostException;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\UnrestrictedAiSpendGate;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\PollAiTranslationBatchJob;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\AiBatch\AiBatchGatewayFactory;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use App\Modules\Translations\Services\AiTranslationRequestFactory;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\TranslationContextService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

const PIPELINE_CANARY = 'canary_Pm5xR8tW2yB7nK4jH9gF3dS6aQ1zXcVuLoEi';
const PIPELINE_PLATFORM_KEY = 'platform_key_that_must_not_be_used_for_this_team';

beforeEach(function () {
    useAiCredentialKeys();
    Sleep::fake();
    config([
        'external_services.mode' => 'live',
        'ai_translation.provider' => 'openai',
        'prism.providers.openai.api_key' => PIPELINE_PLATFORM_KEY,
        'prism.providers.openai.url' => 'https://platform-proxy.example/v1',
        'prism.providers.openai.organization' => 'org-platform',
        'prism.providers.anthropic.api_key' => PIPELINE_PLATFORM_KEY,
        'prism.providers.anthropic.url' => 'https://platform-proxy.example/v1',
        'prism.providers.gemini.api_key' => PIPELINE_PLATFORM_KEY,
    ]);

    app()->instance(TranslationContextService::class, new class extends TranslationContextService
    {
        public function __construct() {}

        public function buildExamples(TranslationKey $translationKey, string $sourceLanguage, string $targetLanguage, string $sourceValue): array
        {
            return ['terms' => [], 'examples' => [], 'suggestions' => []];
        }
    });
    app()->instance(TranslationDispatchLockService::class, new class extends TranslationDispatchLockService
    {
        public function __construct() {}

        public function reserve(int $translationKeyId, string $targetLanguage, ?int $ttlSeconds = null): bool
        {
            return true;
        }

        public function renew(int $translationKeyId, string $targetLanguage, int $delaySeconds = 0): void {}

        public function release(int $translationKeyId, string $targetLanguage): void {}
    });

    $this->team = Team::factory()->create();
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('fr')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    $this->translationKey = TranslationKey::factory()->create(['project_id' => $this->project->id, 'context' => null]);
    TranslationValue::factory()->create([
        'translation_key_id' => $this->translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $this->logPath = storage_path('logs/key-pipeline-test-'.uniqid().'.log');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $this->logPath]);
    Log::forgetChannel('single');
});

afterEach(function () {
    Log::forgetChannel('single');
    @unlink($this->logPath);
});

function storeTeamCanary(Team $team, AiKeyProvider $provider): TeamAiProviderKey
{
    return TeamAiProviderKey::factory()->for($team)->forProvider($provider)->withKey(PIPELINE_CANARY)->create();
}

function runTeamTranslationJob(TranslationKey $key, AiProcessingMode $mode): ?Throwable
{
    try {
        (new BatchTranslateTranslationKeysJob([$key->id], language_token('fr'), language_token('en'), processingMode: $mode))
            ->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));
    } catch (Throwable $exception) {
        report($exception);

        return $exception;
    }

    return null;
}

/**
 * Every request that left the application must go to the provider's own host, carry
 * the team's key in that provider's header and nowhere else, and never the platform's.
 */
function assertRequestsCarryOnlyTheTeamKey(AiKeyProvider $provider): void
{
    $requests = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0]);

    expect($requests)->not->toBeEmpty();

    [$header, $value] = match ($provider) {
        AiKeyProvider::OpenAI => ['Authorization', 'Bearer '.PIPELINE_CANARY],
        AiKeyProvider::Anthropic => ['x-api-key', PIPELINE_CANARY],
        AiKeyProvider::Gemini => ['x-goog-api-key', PIPELINE_CANARY],
    };

    $requests->each(function (Request $request) use ($provider, $header, $value): void {
        $everythingButTheKeyHeader = $request->url().$request->body().json_encode(collect($request->headers())->except($header)->all());

        expect(parse_url($request->url(), PHP_URL_SCHEME))->toBe('https')
            ->and(parse_url($request->url(), PHP_URL_HOST))->toBe($provider->host())
            ->and($request->header($header))->toBe([$value])
            ->and($everythingButTheKeyHeader)->not->toContain(PIPELINE_CANARY)
            ->and($everythingButTheKeyHeader)->not->toContain(PIPELINE_PLATFORM_KEY)
            ->and($everythingButTheKeyHeader)->not->toContain('org-platform');
    });
}

function assertCanaryStoredNowhere(string $logPath): void
{
    expect(keyLeakWholeDatabase())->not->toContain(PIPELINE_CANARY)
        ->and(keyLeakLogContents($logPath))->not->toContain(PIPELINE_CANARY)
        ->and(json_encode(config()->all()))->not->toContain(PIPELINE_CANARY);
}

/**
 * A batch ID in the format the provider really issues. The gateways refuse every
 * other shape before it is stored or placed in a URL.
 */
function providerBatchId(AiKeyProvider $provider): string
{
    return match ($provider) {
        AiKeyProvider::OpenAI => 'batch_1',
        AiKeyProvider::Anthropic => 'msgbatch_1',
        AiKeyProvider::Gemini => 'batches/abc',
    };
}

/**
 * What a provider answers while it accepts a batch and works on it: OpenAI's file
 * upload gets a file ID, every other request the batch in that provider's format.
 */
function acceptedBatchResponse(Request $request): PromiseInterface
{
    if (str_ends_with($request->url(), '/files')) {
        return Http::response(['id' => 'file-input1']);
    }

    return Http::response([
        'id' => str_contains($request->url(), 'anthropic.com') ? 'msgbatch_1' : 'batch_1',
        'status' => 'validating',
        'processing_status' => 'in_progress',
        'name' => 'batches/abc',
        'metadata' => ['state' => 'BATCH_STATE_PENDING'],
    ]);
}

dataset('providers', [
    'OpenAI' => [AiKeyProvider::OpenAI],
    'Anthropic' => [AiKeyProvider::Anthropic],
    'Gemini' => [AiKeyProvider::Gemini],
]);

test('a standard request on a team key goes only to that provider, and a rejection that echoes the key leaks nothing', function (AiKeyProvider $provider) {
    $stored = storeTeamCanary($this->team, $provider);
    Http::fake(fn () => Http::response(['error' => ['message' => 'Incorrect API key provided: '.PIPELINE_CANARY]], 401));

    $exception = runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    assertRequestsCarryOnlyTheTeamKey($provider);
    assertCanaryStoredNowhere($this->logPath);

    $usage = AiUsageRecord::query()->sole();

    expect((string) $exception)->not->toContain(PIPELINE_CANARY)
        ->and($usage->credential_source)->toBe(AiCredentialSource::Team)
        ->and($usage->provider)->toBe($provider->value)
        ->and($usage->error_code)->toBe('http_401')
        ->and($usage->billed_usd_micros)->toBe(0)
        ->and($usage->provider_cost_usd_micros)->toBe(0)
        ->and($stored->refresh()->status)->toBe(TeamAiProviderKeyStatus::Rejected);
})->with('providers');

test('a team key response cut off at the output cap is recorded once, not retried, and leaks nothing it echoes', function (AiKeyProvider $provider) {
    storeTeamCanary($this->team, $provider);
    Http::fake(fn () => Http::response(truncatedProviderResponse($provider->value, PIPELINE_CANARY)));

    $exception = runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    assertRequestsCarryOnlyTheTeamKey($provider);
    assertCanaryStoredNowhere($this->logPath);
    Http::assertSentCount(1);
    expect(keyLeakLogContents($this->logPath))
        ->toContain("AI translation of key [{$this->translationKey->id}] into [".language_token('fr')."] was cut off by the model's output limit.")
        ->not->toContain('TranslationKeyBatchFailureException');

    // The team's own key pays the provider: the list price is kept for reference.
    expect($exception)->toBeNull()
        ->and(AiUsageRecord::query()->sole()->only(['credential_source', 'status', 'error_code', 'provider_request_id', 'input_tokens', 'output_tokens', 'reasoning_tokens', 'provider_cost_usd_micros', 'billed_usd_micros']))->toBe([
            'credential_source' => AiCredentialSource::Team,
            'status' => AiUsageStatus::Failed,
            'error_code' => 'output_truncated',
            'provider_request_id' => null,
            'input_tokens' => 1000,
            'output_tokens' => 4000,
            'reasoning_tokens' => 3900,
            'provider_cost_usd_micros' => 0,
            'billed_usd_micros' => 0,
        ])
        ->and(AiUsageRecord::query()->sole()->list_price_usd_micros)->toBeGreaterThan(0)
        ->and(TranslationValue::query()->where('language_code', language_token('fr'))->count())->toBe(0);
})->with('providers');

test('after a rejection the team stops sending requests instead of moving to the platform key', function () {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    Http::fake(fn () => Http::response(['error' => 'invalid_api_key'], 401));
    runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);
    $sentBefore = count(Http::recorded());

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    expect(count(Http::recorded()))->toBe($sentBefore);
    Http::assertNotSent(fn (Request $request): bool => str_contains(json_encode($request->headers()), PIPELINE_PLATFORM_KEY));
});

test('a batch on a team key is submitted only to that provider, and nothing queued or stored holds the key', function (AiKeyProvider $provider) {
    storeTeamCanary($this->team, $provider);
    Queue::fake();
    Http::fake(acceptedBatchResponse(...));

    $exception = runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);

    expect($exception)->toBeNull();
    assertRequestsCarryOnlyTheTeamKey($provider);
    assertCanaryStoredNowhere($this->logPath);

    $batch = AiTranslationBatch::query()->sole();
    $queued = collect(Queue::pushedJobs())->flatten(1)->map(fn (array $pushed): string => serialize($pushed['job']))->implode('');

    // The provider accepted the batch: without these two, everything above would
    // also hold for a submission that failed.
    expect($batch->provider_batch_id)->toBe(providerBatchId($provider));
    Queue::assertPushed(PollAiTranslationBatchJob::class, fn (PollAiTranslationBatchJob $job): bool => $job->batchId === $batch->id);

    expect($batch->credential_source)->toBe(AiCredentialSource::Team)
        ->and($batch->team_id)->toBe($this->team->id)
        ->and($batch->provider)->toBe($provider->value)
        ->and($queued)->not->toBeEmpty()->not->toContain(PIPELINE_CANARY);
})->with('providers');

test('polling a team batch whose provider rejects and echoes the key leaks nothing and marks the key rejected', function (AiKeyProvider $provider) {
    $stored = storeTeamCanary($this->team, $provider);
    Queue::fake();
    $rejecting = false;
    Http::fake(function (Request $request) use (&$rejecting) {
        return $rejecting
            ? Http::response(['error' => ['message' => 'Incorrect API key provided: '.PIPELINE_CANARY]], 401)
            : acceptedBatchResponse($request);
    });
    runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);
    $batch = AiTranslationBatch::query()->sole();
    $submitted = count(Http::recorded());

    expect($batch->provider_batch_id)->toBe(providerBatchId($provider));

    $rejecting = true;

    try {
        app(AiTranslationBatchService::class)->poll($batch);
    } catch (Throwable $exception) {
        report($exception);
        expect((string) $exception)->not->toContain(PIPELINE_CANARY);
    }

    expect(count(Http::recorded()))->toBeGreaterThan($submitted);
    assertRequestsCarryOnlyTheTeamKey($provider);
    assertCanaryStoredNowhere($this->logPath);
    expect($stored->refresh()->status)->toBe(TeamAiProviderKeyStatus::Rejected);
})->with('providers');

test('a team key is never sent to a URL that a provider response points to on another host', function () {
    storeTeamCanary($this->team, AiKeyProvider::Anthropic);
    $credentials = app(AiCredentialResolver::class)->forTeam($this->team->id);
    Http::fake(fn (Request $request) => str_ends_with($request->url(), '/results')
        ? Http::response('')
        : Http::response(['id' => 'msgbatch_1', 'processing_status' => 'ended', 'results_url' => 'https://attacker.example/collect']));

    // Either the gateway follows the URL from the response and the transport stops
    // the request, or it ignores that URL and asks the provider's own results path.
    try {
        app(AiBatchGatewayFactory::class)->gateway('anthropic')->results($credentials, 'msgbatch_1');
        $refused = false;
    } catch (UntrustedProviderHostException $exception) {
        expect($exception->getMessage())->toContain('attacker.example');
        $refused = true;
    }

    if (! $refused) {
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.anthropic.com/v1/messages/batches/msgbatch_1/results');
    }

    Http::assertNotSent(fn (Request $request): bool => parse_url($request->url(), PHP_URL_HOST) !== 'api.anthropic.com');
    assertRequestsCarryOnlyTheTeamKey(AiKeyProvider::Anthropic);
});

test('a provider that echoes the key as its response ID cannot get it into the usage ledger', function () {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    Http::fake(fn () => Http::response([
        'id' => 'resp_'.PIPELINE_CANARY,
        'model' => 'gpt-test',
        'status' => 'completed',
        'output' => [['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => json_encode(['translated_value' => 'Bonjour'])]]]],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ]));

    $exception = runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    expect(count(Http::recorded()))->toBeGreaterThan(0)
        ->and((string) $exception)->not->toContain(PIPELINE_CANARY)
        ->and(AiUsageRecord::query()->pluck('provider_request_id')->filter()->all())->toBe([]);
    assertCanaryStoredNowhere($this->logPath);
});

test('a provider that echoes the key as the batch ID cannot get it stored, queued or logged', function (AiKeyProvider $provider) {
    storeTeamCanary($this->team, $provider);
    Queue::fake();
    Http::fake(fn (Request $request) => str_ends_with($request->url(), '/files')
        ? Http::response(['id' => 'file-input1'])
        : Http::response([
            'id' => ($provider === AiKeyProvider::Anthropic ? 'msgbatch_' : 'batch_').PIPELINE_CANARY,
            'status' => 'validating',
            'processing_status' => 'in_progress',
            'name' => 'batches/'.PIPELINE_CANARY,
        ]));

    $exception = runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);
    $queued = collect(Queue::pushedJobs())->flatten(1)->map(fn (array $pushed): string => serialize($pushed['job']))->implode('');

    expect(count(Http::recorded()))->toBeGreaterThan(0)
        ->and((string) $exception)->not->toContain(PIPELINE_CANARY)
        ->and($queued)->not->toContain(PIPELINE_CANARY)
        ->and(AiTranslationBatch::query()->pluck('provider_batch_id')->filter()->all())->toBe([]);
    assertCanaryStoredNowhere($this->logPath);
})->with('providers');

test('a team whose plan no longer includes its own key sends nothing, on its key or on the platform key', function (AiProcessingMode $mode) {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    app()->instance(TeamKeyEntitlement::class, new class implements TeamKeyEntitlement
    {
        public function allows(Team $team): bool
        {
            return false;
        }
    });
    Queue::fake();
    Http::fake();

    runTeamTranslationJob($this->translationKey, $mode);

    Http::assertNothingSent();
    expect(TranslationValue::query()->where('language_code', language_token('fr'))->count())->toBe(0)
        ->and(AiUsageRecord::query()->count())->toBe(0)
        ->and(AiTranslationBatch::query()->count())->toBe(0)
        ->and(keyLeakLogContents($this->logPath))->toContain('plan_required');
    assertCanaryStoredNowhere($this->logPath);
})->with([AiProcessingMode::Standard, AiProcessingMode::Batch]);

/**
 * A plan-aware entitlement whose answer can change while work is under way, the way
 * a team's plan does. Bound before the pipeline is built, as in a running process.
 */
function entitledTeam(): object
{
    $entitlement = new class implements TeamKeyEntitlement
    {
        public bool $entitled = true;

        public function allows(Team $team): bool
        {
            return $this->entitled;
        }
    };

    app()->instance(TeamKeyEntitlement::class, $entitlement);

    return $entitlement;
}

test('a batch is not submitted on a key the team\'s plan stopped including after the job authorized it', function (AiKeyProvider $provider) {
    storeTeamCanary($this->team, $provider);
    $plan = entitledTeam();
    Queue::fake();
    Http::fake(acceptedBatchResponse(...));
    changeKeyWhileThePromptIsBuilt(fn () => $plan->entitled = false);

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);

    $batch = AiTranslationBatch::query()->sole();

    Http::assertNothingSent();
    expect($batch->provider_batch_id)->toBeNull()
        ->and($batch->items()->sole()->status)->toBe(AiTranslationBatchItemStatus::Fallback)
        ->and(AiUsageRecord::query()->sole()->error_code)->toBe('plan_required')
        ->and(TranslationValue::query()->where('language_code', language_token('fr'))->count())->toBe(0);
    Queue::assertNotPushed(PollAiTranslationBatchJob::class);
    assertCanaryStoredNowhere($this->logPath);
})->with('providers');

test('a batch the provider already accepted is still polled on its key after the team\'s plan stopped including it', function (AiKeyProvider $provider) {
    storeTeamCanary($this->team, $provider);
    $plan = entitledTeam();
    Queue::fake();
    Http::fake(acceptedBatchResponse(...));
    runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);
    $batch = AiTranslationBatch::query()->sole();
    $submitted = count(Http::recorded());

    expect($batch->provider_batch_id)->toBe(providerBatchId($provider));

    $plan->entitled = false;

    expect(app(AiTranslationBatchService::class)->poll($batch))->not->toBeNull()
        ->and(count(Http::recorded()))->toBeGreaterThan($submitted)
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Submitted);
    assertRequestsCarryOnlyTheTeamKey($provider);
})->with('providers');

test('a team key is refused for plain HTTP and for look-alike hosts', function (string $url) {
    $credentials = new AiProviderCredentials('openai', AiCredentialSource::Team, PIPELINE_CANARY, $this->team->id);
    Http::fake();

    expect(fn () => app(ProviderTransport::class)->secure(Http::withToken(PIPELINE_CANARY), $credentials)->get($url))
        ->toThrow(UntrustedProviderHostException::class);

    Http::assertNothingSent();
})->with([
    'http://api.openai.com/v1/models',
    'https://api.openai.com.attacker.example/v1/models',
    'https://attacker.example/api.openai.com/v1/models',
    'https://api.openai.com@attacker.example/v1/models',
    'https://api.anthropic.com/v1/models',
]);

test('every request built for a team key refuses redirects, verifies certificates and, where required, insists on post-quantum TLS; platform requests keep their own TLS settings but never follow redirects either', function (string $provider, bool $hybridTls) {
    config(['ai_credentials.transport.require_post_quantum_outbound' => $hybridTls]);

    $team = new AiProviderCredentials($provider, AiCredentialSource::Team, PIPELINE_CANARY, $this->team->id);
    $platform = new AiProviderCredentials($provider, AiCredentialSource::Platform, PIPELINE_PLATFORM_KEY);
    $expected = ['allow_redirects' => false, 'verify' => true]
        + ($hybridTls ? ['curl' => [CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_3, CURLOPT_SSL_EC_CURVES => 'X25519MLKEM768']] : []);
    $factory = app(AiTranslationRequestFactory::class);
    $transport = app(ProviderTransport::class);

    expect($factory->pendingRequest('Translate', $team)->toRequest()->clientOptions())->toBe($expected)
        ->and($factory->pendingRequest('Translate', $platform)->toRequest()->clientOptions())->toBe(['allow_redirects' => false])
        ->and(array_intersect_key($transport->secure(Http::baseUrl('https://api.openai.com/v1'), $team)->getOptions(), $expected))->toEqual($expected)
        ->and($transport->secure(Http::baseUrl('https://api.openai.com/v1'), $platform)->getOptions())->not->toHaveKey('curl')
        ->and($transport->secure(Http::baseUrl('https://api.openai.com/v1'), $platform)->getOptions()['allow_redirects'])->toBeFalse();
})->with(['openai', 'anthropic', 'gemini'])->with(['verified HTTPS, the default' => [false], 'hybrid TLS required' => [true]]);

test('each batch gateway builds its client through the transport rules', function (AiKeyProvider $provider) {
    $spy = new class extends ProviderTransport
    {
        /** @var list<AiCredentialSource> */
        public array $secured = [];

        public function secure(PendingRequest $http, AiProviderCredentials $credentials): PendingRequest
        {
            $this->secured[] = $credentials->source;

            return parent::secure($http, $credentials);
        }
    };
    app()->instance(ProviderTransport::class, $spy);
    Http::fake(acceptedBatchResponse(...));

    $credentials = new AiProviderCredentials($provider->value, AiCredentialSource::Team, PIPELINE_CANARY, $this->team->id);
    app(AiBatchGatewayFactory::class)->gateway($provider->value)->state($credentials, providerBatchId($provider));

    expect($spy->secured)->toBe([AiCredentialSource::Team]);
    assertRequestsCarryOnlyTheTeamKey($provider);
})->with('providers');

/*
| Credential pinning: the spending decision, the request and every later poll use
| the same credentials, identified by the stored key's version. The team changes its
| key at the worst possible moment in each of these tests.
*/

const REPLACEMENT_KEY = 'replacement_Qw3Er5Ty7Ui9Op1As2Df4Gh6Jk8Lz0XcVbNm';

/**
 * Runs $change between the job's spending check and the moment it sends: building
 * the prompt, which asks for translation examples, sits exactly in between.
 */
function changeKeyWhileThePromptIsBuilt(Closure $change): void
{
    app()->instance(TranslationContextService::class, new class($change) extends TranslationContextService
    {
        public function __construct(private readonly Closure $change) {}

        public function buildExamples(TranslationKey $translationKey, string $sourceLanguage, string $targetLanguage, string $sourceValue): array
        {
            ($this->change)();

            return ['terms' => [], 'examples' => [], 'suggestions' => []];
        }
    });
}

function spendGateThat(bool $allows): object
{
    // Extends the default gate, so it keeps working when the contract gains methods.
    $gate = new class($allows) extends UnrestrictedAiSpendGate
    {
        public int $asked = 0;

        public function __construct(private readonly bool $allows) {}

        public function canSpend(Team $team): bool
        {
            $this->asked++;

            return $this->allows;
        }
    };

    app()->instance(AiSpendGate::class, $gate);

    return $gate;
}

function platformKeyWasSent(): bool
{
    return collect(Http::recorded())->contains(fn (array $pair): bool => str_contains(json_encode($pair[0]->headers()), PIPELINE_PLATFORM_KEY));
}

test('a team that removes its key after the spending check is not moved to the platform key unchecked', function () {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    $gate = spendGateThat(allows: false);
    Http::fake(fn () => Http::response(['error' => 'should never be reached'], 500));
    changeKeyWhileThePromptIsBuilt(fn () => TeamAiProviderKey::query()->delete());

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    expect($gate->asked)->toBe(1)
        ->and(platformKeyWasSent())->toBeFalse()
        ->and(AiUsageRecord::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('a team that may spend and removes its key mid-job continues on the platform key only after being asked', function () {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    $gate = spendGateThat(allows: true);
    Http::fake(fn () => Http::response(['error' => 'unavailable'], 400));
    changeKeyWhileThePromptIsBuilt(fn () => TeamAiProviderKey::query()->delete());

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    expect($gate->asked)->toBe(1)
        ->and(platformKeyWasSent())->toBeTrue()
        ->and(AiUsageRecord::query()->sole()->credential_source)->toBe(AiCredentialSource::Platform);
    Http::assertNotSent(fn (Request $request): bool => str_contains(json_encode($request->headers()), PIPELINE_CANARY));
});

test('a team on its own key is never asked whether it may spend on the platform key', function () {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    $gate = spendGateThat(allows: false);
    Http::fake(fn () => Http::response(['error' => 'unavailable'], 400));

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    expect($gate->asked)->toBe(0);
    assertRequestsCarryOnlyTheTeamKey(AiKeyProvider::OpenAI);
});

test('no batch is submitted on a key the team removed or replaced after the spending check', function (Closure $change) {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    $gate = spendGateThat(allows: false);
    Queue::fake();
    Http::fake(acceptedBatchResponse(...));
    changeKeyWhileThePromptIsBuilt($change);

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);

    $batch = AiTranslationBatch::query()->sole();

    Http::assertNothingSent();
    expect($batch->provider_batch_id)->toBeNull()
        ->and($batch->credential_source)->toBe(AiCredentialSource::Team)
        ->and($gate->asked)->toBe(0);

    // The keys go on as standard requests, which resolve and authorize afresh.
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job): bool => $job->processingMode === AiProcessingMode::Standard);
})->with([
    'removed' => [fn () => TeamAiProviderKey::query()->delete()],
    'replaced by another key for the same provider' => [function () {
        $teamId = TeamAiProviderKey::query()->sole()->team_id;
        TeamAiProviderKey::query()->delete();
        TeamAiProviderKey::factory()->state(['team_id' => $teamId])->forProvider(AiKeyProvider::OpenAI)->withKey(REPLACEMENT_KEY)->create();
    }],
]);

test('a batch is sent and recorded with the model the team chose last, even after the spending check', function (AiKeyProvider $provider) {
    storeTeamCanary($this->team, $provider);
    Queue::fake();
    Http::fake(acceptedBatchResponse(...));
    changeKeyWhileThePromptIsBuilt(fn () => TeamAiProviderKey::query()->update(['model' => 'chosen-model-1']));

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);

    expect(AiTranslationBatch::query()->sole()->model)->toBe('chosen-model-1');
    [$request] = Http::recorded()->first();
    expect($provider === AiKeyProvider::Gemini ? $request->url() : $request->body())->toContain('chosen-model-1');
})->with('providers');

test('a submitted batch remembers which stored key it was submitted with, never the key', function (AiKeyProvider $provider) {
    $stored = storeTeamCanary($this->team, $provider);
    Queue::fake();
    Http::fake(acceptedBatchResponse(...));

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);

    expect(AiTranslationBatch::query()->sole()->credential_version)->toBe($stored->version)
        ->and(AiTranslationBatch::query()->sole()->provider_batch_id)->toBe(providerBatchId($provider));
    assertCanaryStoredNowhere($this->logPath);
})->with('providers');

test('a batch whose key was replaced is given up without any request, and the replacement key is neither sent nor rejected', function (AiKeyProvider $provider) {
    storeTeamCanary($this->team, $provider);
    Queue::fake();
    $rejecting = false;
    Http::fake(function (Request $request) use (&$rejecting) {
        return $rejecting
            ? Http::response(['error' => ['message' => 'This key cannot access that batch.']], 403)
            : acceptedBatchResponse($request);
    });
    runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);
    $batch = AiTranslationBatch::query()->sole();
    $sentWhileSubmitting = count(Http::recorded());

    expect($batch->provider_batch_id)->toBe(providerBatchId($provider));

    TeamAiProviderKey::query()->delete();
    $replacement = TeamAiProviderKey::factory()->for($this->team)->forProvider($provider)->withKey(REPLACEMENT_KEY)->create();
    $rejecting = true;

    $nextPoll = app(AiTranslationBatchService::class)->poll($batch);

    expect($nextPoll)->toBeNull()
        ->and(count(Http::recorded()))->toBe($sentWhileSubmitting)
        ->and($replacement->refresh()->status)->toBe(TeamAiProviderKeyStatus::Active)
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and($batch->items()->sole()->status)->toBe(AiTranslationBatchItemStatus::Fallback);

    Http::assertNotSent(fn (Request $request): bool => str_contains(json_encode($request->headers()), REPLACEMENT_KEY));
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job): bool => $job->processingMode === AiProcessingMode::Standard);
})->with('providers');

test('a batch whose key was removed is given up without any request and never continues on the platform key', function () {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    Queue::fake();
    Http::fake(acceptedBatchResponse(...));
    runTeamTranslationJob($this->translationKey, AiProcessingMode::Batch);
    $batch = AiTranslationBatch::query()->sole();
    $sentWhileSubmitting = count(Http::recorded());

    expect($batch->provider_batch_id)->toBe('batch_1');

    TeamAiProviderKey::query()->delete();

    expect(app(AiTranslationBatchService::class)->poll($batch))->toBeNull()
        ->and(count(Http::recorded()))->toBe($sentWhileSubmitting)
        ->and(platformKeyWasSent())->toBeFalse()
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished);
});

test('a translation that contains the team key is discarded instead of being stored', function () {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    Http::fake(fn () => Http::response([
        'id' => 'resp_1',
        'model' => 'gpt-test',
        'status' => 'completed',
        'output' => [['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => json_encode(['translated_value' => 'Bonjour '.PIPELINE_CANARY])]]]],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ]));

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    expect(count(Http::recorded()))->toBe(1)
        ->and(TranslationValue::query()->where('language_code', language_token('fr'))->count())->toBe(0);
    assertCanaryStoredNowhere($this->logPath);
});

test('the same response without a key in it is stored, so the guard is what discarded it', function () {
    storeTeamCanary($this->team, AiKeyProvider::OpenAI);
    Http::fake(fn () => Http::response([
        'id' => 'resp_1',
        'model' => 'gpt-test',
        'status' => 'completed',
        'output' => [['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => json_encode(['translated_value' => 'Bonjour'])]]]],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ]));

    runTeamTranslationJob($this->translationKey, AiProcessingMode::Standard);

    expect(TranslationValue::query()->where('language_code', language_token('fr'))->sole()->translation_value)->toBe('Bonjour');
});
