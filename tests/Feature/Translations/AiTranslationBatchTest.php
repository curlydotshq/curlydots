<?php

use App\Models\Project;
use App\Models\Team;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSecretDetector;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Contracts\AiSpendStatus;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Exceptions\AiSpendAlreadySettledException;
use App\Modules\AiUsage\Exceptions\UnpricedPlatformModelException;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\AiUsageFieldFilter;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use App\Modules\AiUsage\Services\AiUsageReport;
use App\Modules\AiUsage\Services\UnrestrictedAiSpendGate;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Services\CreditBalanceSpendGate;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\HostedSpend;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Actions\StoreTranslationKeys;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Exceptions\AiBatchSubmissionUncertainException;
use App\Modules\Translations\Exceptions\AiInputBoundExceededException;
use App\Modules\Translations\Exceptions\AiOutputTruncatedException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\TeamAiCredentialsUnavailableException;
use App\Modules\Translations\Exceptions\TranslationKeyBatchFailureException;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\PollAiTranslationBatchJob;
use App\Modules\Translations\Jobs\ResumeStalledAiTranslationBatchesJob;
use App\Modules\Translations\Jobs\ResumeTeamTranslationsJob;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use App\Modules\Translations\Models\AiTranslationOutput;
use App\Modules\Translations\Models\AiTranslationTruncation;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\AiBatch\AiBatchState;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use App\Modules\Translations\Services\AiBatch\AnthropicBatchGateway;
use App\Modules\Translations\Services\AiBatch\GeminiBatchGateway;
use App\Modules\Translations\Services\AiBatch\OpenAiBatchGateway;
use App\Modules\Translations\Services\AiSpendReservations;
use App\Modules\Translations\Services\AiTranslationBlockNotice;
use App\Modules\Translations\Services\AiTranslationClient;
use App\Modules\Translations\Services\AiTranslationRequestFactory;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\DeferredTranslationJobs;
use App\Modules\Translations\Services\TranslationContextService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-21 10:00:00');
    Sleep::fake();
    config()->set('external_services.mode', 'live');
    config()->set('ai_translation.qa.judges', []);
    config()->set('prism.providers.openai.api_key', 'sk-platform');
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-platform');
    config()->set('prism.providers.gemini.api_key', 'gemini-platform');

    app()->instance(TranslationContextService::class, new class extends TranslationContextService
    {
        public function __construct() {}

        public function buildExamples(TranslationKey $translationKey, string $sourceLanguage, string $targetLanguage, string $sourceValue): array
        {
            return ['terms' => [], 'examples' => [], 'suggestions' => []];
        }
    });

    $this->locks = new class extends TranslationDispatchLockService
    {
        /** @var list<string> */
        public array $calls = [];

        public function reserve(int $translationKeyId, string $targetLanguage, ?int $ttlSeconds = null): bool
        {
            $this->calls[] = "reserve:{$translationKeyId}";

            return true;
        }

        public function renew(int $translationKeyId, string $targetLanguage, int $delaySeconds = 0): void
        {
            $this->calls[] = "renew:{$translationKeyId}";
        }

        public function release(int $translationKeyId, string $targetLanguage): void
        {
            $this->calls[] = "release:{$translationKeyId}";
        }
    };
    app()->instance(TranslationDispatchLockService::class, $this->locks);
});

/** Requests are charged as on the hosted version, but no team needs credit. */
function billWithoutCreditLimits(): void
{
    config()->set('billing.enabled', true);
    app()->instance(AiSpendGate::class, new UnrestrictedAiSpendGate);
}

function batchTestProject(?Team $team = null): Project
{
    $project = Project::factory()->create($team === null ? [] : ['team_id' => $team->id]);
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('fr')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));

    return $project;
}

function batchTestKey(Project $project, string $source): TranslationKey
{
    $key = TranslationKey::factory()->create(['project_id' => $project->id, 'context' => null]);
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => $source,
        'version' => 0,
    ]);

    return $key;
}

/**
 * @param  list<int>  $keyIds
 */
function runBatchJob(array $keyIds, AiProcessingMode $mode = AiProcessingMode::Batch): void
{
    (new BatchTranslateTranslationKeysJob($keyIds, language_token('fr'), language_token('en'), processingMode: $mode))
        ->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));
}

function latestFrenchValue(TranslationKey $key): ?string
{
    return app(TranslationValueRepository::class)->getLatestValuesForKey($key)->get(language_token('fr'))?->translation_value;
}

function standardTranslationResponse(string $value): StructuredResponse
{
    return new StructuredResponse(
        steps: new Collection,
        text: '',
        structured: ['translated_value' => $value],
        finishReason: FinishReason::Stop,
        usage: new Usage(promptTokens: 1000, completionTokens: 100),
        meta: new Meta('standard-1', 'model'),
    );
}

/**
 * A stateful stand-in for one provider's batch API. The batch stays in progress until
 * it is cancelled; it then settles with the first request finished and the second
 * not processed, the way all three providers return a cancelled batch.
 *
 * @return object{customIds: list<string>, bodies: list<array<string, mixed>>, cancels: int, deletes: list<string>, sent: list<string>}
 */
function fakeBatchProvider(string $provider): object
{
    $server = new class
    {
        /** @var list<string> */
        public array $customIds = [];

        /** @var list<array<string, mixed>> */
        public array $bodies = [];

        public bool $completed = false;

        public int $cancels = 0;

        public int $statusReadsAfterCancel = 0;

        /** @var list<string> */
        public array $deletes = [];

        /** @var list<string> */
        public array $sent = [];
    };

    $translation = '{"translated_value":"Bonjour"}';

    Http::fake(function (Request $request) use ($server, $provider, $translation) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $server->sent[] = $request->method().' '.$path;

        if ($request->method() === 'DELETE') {
            $server->deletes[] = $path;

            return Http::response([]);
        }

        if ($provider === 'openai') {
            return match (true) {
                $path === '/v1/files' => (function () use ($server, $request) {
                    $contents = collect($request->data())->firstWhere('name', 'file')['contents'];
                    foreach (preg_split('/\n/', (string) $contents) as $line) {
                        $decoded = json_decode($line, true);
                        $server->customIds[] = $decoded['custom_id'];
                        $server->bodies[] = $decoded['body'];
                    }

                    return Http::response(['id' => 'file-in']);
                })(),
                $path === '/v1/batches' => Http::response(['id' => 'batch_1', 'status' => 'validating']),
                $path === '/v1/batches/batch_1/cancel' => (function () use ($server) {
                    $server->cancels++;

                    return Http::response(['id' => 'batch_1', 'status' => 'cancelling']);
                })(),
                $path === '/v1/batches/batch_1' && $server->completed => Http::response([
                    'id' => 'batch_1', 'status' => 'completed', 'input_file_id' => 'file-in', 'output_file_id' => 'file-out',
                ]),
                $path === '/v1/batches/batch_1' => Http::response($server->cancels === 0
                    ? ['id' => 'batch_1', 'status' => 'in_progress', 'input_file_id' => 'file-in']
                    : ($server->statusReadsAfterCancel++ === 0
                        ? ['id' => 'batch_1', 'status' => 'cancelling', 'input_file_id' => 'file-in']
                        : ['id' => 'batch_1', 'status' => 'cancelled', 'input_file_id' => 'file-in', 'output_file_id' => 'file-out', 'error_file_id' => 'file-err'])),
                $path === '/v1/files/file-out/content' => Http::response(json_encode([
                    'custom_id' => $server->customIds[0],
                    'response' => ['status_code' => 200, 'body' => [
                        'id' => 'resp_1',
                        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $translation]]]],
                        'usage' => ['input_tokens' => 1000, 'output_tokens' => 100, 'output_tokens_details' => ['reasoning_tokens' => 40]],
                    ]],
                    'error' => null,
                ])),
                $path === '/v1/files/file-err/content' => Http::response(json_encode([
                    'custom_id' => $server->customIds[1],
                    'response' => null,
                    'error' => ['code' => 'batch_cancelled', 'message' => 'Batch was cancelled.'],
                ])),
                default => Http::response(['error' => 'unexpected '.$path], 404),
            };
        }

        if ($provider === 'anthropic') {
            return match (true) {
                $path === '/v1/messages/batches' => (function () use ($server, $request) {
                    foreach ($request->data()['requests'] as $batchRequest) {
                        $server->customIds[] = $batchRequest['custom_id'];
                        $server->bodies[] = $batchRequest['params'];
                    }

                    return Http::response(['id' => 'msgbatch_1', 'processing_status' => 'in_progress']);
                })(),
                $path === '/v1/messages/batches/msgbatch_1/cancel' => (function () use ($server) {
                    $server->cancels++;

                    return Http::response(['id' => 'msgbatch_1', 'processing_status' => 'canceling']);
                })(),
                $path === '/v1/messages/batches/msgbatch_1' => Http::response($server->cancels === 0
                    ? ['id' => 'msgbatch_1', 'processing_status' => 'in_progress']
                    : ($server->statusReadsAfterCancel++ === 0
                        ? ['id' => 'msgbatch_1', 'processing_status' => 'canceling']
                        : ['id' => 'msgbatch_1', 'processing_status' => 'ended', 'results_url' => 'https://api.anthropic.com/v1/messages/batches/msgbatch_1/results'])),
                $path === '/v1/messages/batches/msgbatch_1/results' => Http::response(implode("\n", [
                    json_encode(['custom_id' => $server->customIds[0], 'result' => ['type' => 'succeeded', 'message' => [
                        'id' => 'msg_1',
                        'content' => [['type' => 'text', 'text' => $translation]],
                        'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
                    ]]]),
                    json_encode(['custom_id' => $server->customIds[1], 'result' => ['type' => 'canceled']]),
                ])),
                default => Http::response(['error' => 'unexpected '.$path], 404),
            };
        }

        return match (true) {
            $path === '/v1beta/models/gemini-3.5-flash-lite:batchGenerateContent' => (function () use ($server, $request) {
                foreach ($request->data()['batch']['input_config']['requests']['requests'] as $inline) {
                    $server->customIds[] = $inline['metadata']['key'];
                    $server->bodies[] = $inline['request'];
                }

                return Http::response(['name' => 'batches/abc', 'metadata' => ['state' => 'BATCH_STATE_PENDING']]);
            })(),
            $path === '/v1beta/batches/abc:cancel' => (function () use ($server) {
                $server->cancels++;

                return Http::response([]);
            })(),
            // Gemini first shows CANCELLED without results, then settles to SUCCEEDED with them.
            $path === '/v1beta/batches/abc' => Http::response($server->cancels === 0
                ? ['name' => 'batches/abc', 'metadata' => ['state' => 'BATCH_STATE_RUNNING']]
                : ($server->statusReadsAfterCancel++ === 0
                    ? ['name' => 'batches/abc', 'metadata' => ['state' => 'BATCH_STATE_CANCELLED'], 'done' => true, 'error' => ['code' => 13]]
                    : ['name' => 'batches/abc', 'metadata' => ['state' => 'BATCH_STATE_SUCCEEDED'], 'done' => true, 'response' => ['inlinedResponses' => ['inlinedResponses' => [
                        ['metadata' => ['key' => $server->customIds[0]], 'response' => [
                            'responseId' => 'gem_1',
                            'candidates' => [['content' => ['parts' => [['text' => $translation]]]]],
                            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 60, 'thoughtsTokenCount' => 40],
                        ]],
                        ['metadata' => ['key' => $server->customIds[1]], 'error' => ['code' => 1, 'message' => 'The operation was cancelled.']],
                    ]]]])),
            default => Http::response(['error' => 'unexpected '.$path], 404),
        };
    });

    return $server;
}

test('a batch that has not finished after an hour is cancelled, its finished result is kept, and only the rest is sent as a standard request', function (string $provider, int $batchListPrice, string $requestId, array $expectedDeletes): void {
    billWithoutCreditLimits();
    config()->set('ai_translation.provider', $provider);
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $goodbye = batchTestKey($project, 'Goodbye');
    $server = fakeBatchProvider($provider);

    runBatchJob([$hello->id, $goodbye->id]);

    $batch = AiTranslationBatch::query()->sole();
    expect($server->customIds)->toHaveCount(2)
        ->and($batch->provider)->toBe($provider)
        ->and($batch->provider_batch_id)->not->toBeNull();
    Queue::assertPushed(PollAiTranslationBatchJob::class, fn (PollAiTranslationBatchJob $job) => $job->batchId === $batch->id);
    $service = app(AiTranslationBatchService::class);

    Carbon::setTestNow(now()->addMinutes(59));
    expect($service->poll($batch->refresh()))->toBe(60)
        ->and($server->cancels)->toBe(0);

    Carbon::setTestNow(now()->addMinutes(2));
    $polls = 0;
    while ($service->poll($batch->refresh()) !== null) {
        expect(++$polls)->toBeLessThan(5);
        Carbon::setTestNow(now()->addMinute());
    }

    expect($server->cancels)->toBe(1)
        ->and(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(latestFrenchValue($goodbye))->toBeNull()
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and($server->deletes)->toBe($expectedDeletes);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->translationKeyIds === [$goodbye->id]
        && $job->processingMode === AiProcessingMode::Standard);

    $fake = Prism::fake([standardTranslationResponse('Au revoir')]);
    Redis::shouldReceive('command')->andReturn(true);
    runBatchJob([$goodbye->id], AiProcessingMode::Standard);

    $fake->assertCallCount(1);
    expect(latestFrenchValue($goodbye))->toBe('Au revoir');

    $rows = AiUsageRecord::query()->orderBy('id')->get()->map(fn (AiUsageRecord $record) => [
        $record->translation_key_id,
        $record->processing_mode->value,
        $record->status->value,
        $record->error_code,
        $record->list_price_usd_micros,
        $record->provider_cost_usd_micros,
        $record->billed_usd_micros,
    ])->all();
    $standardListPrice = $rows[2][4];
    expect($rows)->toBe([
        [$hello->id, 'batch', 'succeeded', null, $batchListPrice, intdiv($batchListPrice, 2), (int) round($batchListPrice * 115 / 100)],
        [$goodbye->id, 'batch', 'failed', $provider === 'anthropic' ? 'batch_canceled' : 'batch_cancelled', 0, 0, 0],
        [$goodbye->id, 'standard', 'succeeded', null, $standardListPrice, $standardListPrice, (int) round($standardListPrice * 115 / 100)],
    ])->and(AiUsageRecord::query()->where('processing_mode', 'batch')->where('status', 'succeeded')->value('provider_request_id'))->toBe($requestId);
})->with([
    // 1,000 input × $1 + 100 output × $5 per 1M tokens.
    'openai' => ['openai', 1500, 'resp_1', ['/v1/files/file-in', '/v1/files/file-out', '/v1/files/file-err']],
    // 1,000 input × $2 + 100 output × $10.
    'anthropic' => ['anthropic', 3000, 'msg_1', ['/v1/messages/batches/msgbatch_1']],
    // 1,000 input × $0.30 + (60 output + 40 thinking) × $2.50.
    'gemini' => ['gemini', 550, 'gem_1', ['/v1beta/batches/abc']],
]);

test('batch requests carry the same body the standard request would send', function (string $provider, string $model): void {
    config()->set('ai_translation.provider', $provider);
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $server = fakeBatchProvider($provider);

    runBatchJob([$hello->id]);

    $body = json_encode($server->bodies[0]);
    expect($body)->toContain('Hello')
        ->and($body)->toContain('translated_value');
    if ($provider !== 'gemini') {
        expect($server->bodies[0]['model'])->toBe($model);
    } else {
        expect($server->sent)->toContain("POST /v1beta/models/{$model}:batchGenerateContent");
    }
})->with([
    ['openai', 'gpt-6.1-terra'],
    ['anthropic', 'claude-sonnet-5-5'],
    ['gemini', 'gemini-3.5-flash-lite'],
]);

test('examples that share an inflected term with the text are put into the prompt', function (AiProcessingMode $mode): void {
    app()->offsetUnset(TranslationContextService::class);
    Queue::fake();
    $project = batchTestProject();
    editFrenchValue(batchTestKey($project, 'Archived categories'), 0);
    $key = batchTestKey($project, 'Rename the category');
    $server = fakeBatchProvider('openai');
    $prism = Prism::fake([standardTranslationResponse('Renommer la catégorie')]);

    runBatchJob([$key->id], $mode);

    if ($mode === AiProcessingMode::Batch) {
        expect(json_encode($server->bodies[0]))->toContain('Archived categories')->toContain('Salut (edited)');
    } else {
        $prism->assertRequest(fn (array $requests) => expect($requests[0]->prompt())->toContain('Archived categories')->toContain('Salut (edited)'));
    }
})->with([AiProcessingMode::Standard, AiProcessingMode::Batch]);

test('a batch that finishes in time is used without any standard request', function (): void {
    config()->set('external_services.mode', 'mock');
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $fake = Prism::fake([]);

    runBatchJob([$hello->id]);

    $fake->assertCallCount(0);
    expect(latestFrenchValue($hello))->toBe('[mock] Hello')
        ->and(AiTranslationBatchItem::query()->sole()->status)->toBe(AiTranslationBatchItemStatus::Completed)
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
    $record = AiUsageRecord::query()->sole();
    expect($record->processing_mode)->toBe(AiProcessingMode::Batch)
        ->and($record->list_price_usd_micros)->toBeGreaterThan(0)
        ->and($record->provider_cost_usd_micros)->toBe(0)
        ->and($record->billed_usd_micros)->toBe(0);
});

test('gemini never cancels a batch that already succeeded, because that would erase its results', function (): void {
    Http::fake(['*/v1beta/batches/abc' => Http::response(['name' => 'batches/abc', 'metadata' => ['state' => 'BATCH_STATE_SUCCEEDED']])]);
    $credentials = new AiProviderCredentials('gemini', AiCredentialSource::Platform, 'gemini-platform');

    app(GeminiBatchGateway::class)->cancel($credentials, 'batches/abc');

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), ':cancel'));
    Http::assertSent(fn (Request $request) => $request->hasHeader('x-goog-api-key', 'gemini-platform') && ! str_contains($request->url(), 'key='));
});

test('batch gateways retry server errors with backoff and turn client errors into short error codes', function (): void {
    $credentials = new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
    Http::fakeSequence('api.openai.com/v1/batches/batch_1')
        ->push(['error' => 'overloaded'], 503)
        ->push(['error' => 'overloaded'], 500)
        ->push(['id' => 'batch_1', 'status' => 'in_progress']);

    expect(app(OpenAiBatchGateway::class)->state($credentials, 'batch_1'))->toBe(AiBatchState::InProgress);
    Sleep::assertSleptTimes(2);

    Http::fake(['api.openai.com/v1/batches/batch_2' => Http::response(['error' => ['message' => 'Incorrect API key provided: sk-platform']], 401)]);
    expect(fn () => app(OpenAiBatchGateway::class)->state($credentials, 'batch_2'))
        ->toThrow(fn (AiProviderRequestException $exception) => expect($exception->errorCode)->toBe('http_401')
            ->and($exception->getMessage())->not->toContain('sk-platform'));
});

test('a rejected batch submission records the failure and falls back to standard requests', function (): void {
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    Http::fake(['api.openai.com/v1/files' => Http::response(['error' => 'bad request'], 400)]);

    runBatchJob([$hello->id]);

    expect(AiUsageRecord::query()->sole()->only(['processing_mode', 'status', 'error_code', 'billed_usd_micros']))->toBe([
        'processing_mode' => AiProcessingMode::Batch,
        'status' => AiUsageStatus::Failed,
        'error_code' => 'http_400',
        'billed_usd_micros' => 0,
    ])->and(AiTranslationBatchItem::query()->sole()->status)->toBe(AiTranslationBatchItemStatus::Fallback);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->translationKeyIds === [$hello->id]
        && $job->processingMode === AiProcessingMode::Standard);
});

test('a fallback follow-up keeps the original target version and skips a human edit', function (): void {
    Queue::fake();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    Http::fake(['*' => Http::response([], 400)]);
    runBatchJob([$hello->id]);
    $fallback = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    $fallback->maxDurationSeconds = 0;
    handleJob($fallback);
    $followUp = Queue::pushed(BatchTranslateTranslationKeysJob::class)->last();
    $followUp->maxDurationSeconds = 120;
    TranslationValue::factory()->create(['translation_key_id' => $hello->id, 'language_code' => language_token('fr'), 'translation_value' => 'Salut', 'version' => 1]);

    $provider = Prism::fake([standardTranslationResponse('Bonjour')]);
    handleJob(unserialize(serialize($followUp)));

    expect(latestFrenchValue($hello))->toBe('Salut')
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
    $provider->assertCallCount(0);
});

/**
 * Saves a person's French translation over the version the AI job started from.
 */
function editFrenchValue(TranslationKey $key, int $expectedVersion = 1): void
{
    app(TranslationValueRepository::class)->createNextVersions($key, [[
        'language_code' => language_token('fr'), 'expected_version' => $expectedVersion, 'value' => 'Salut (edited)',
    ]]);
}

/**
 * A key whose French value is already at version 1 when the AI job starts.
 */
function translatedBatchTestKey(Project $project, string $source): TranslationKey
{
    $key = batchTestKey($project, 'Earlier '.$source);
    $original = $key->translationValues()->sole();
    TranslationValue::factory()->for($key)->forLanguage(language_token('fr'))->create([
        'translation_value' => 'Ancien', 'version' => 1, 'source_value_id' => $original->id,
    ]);
    TranslationValue::factory()->for($key)->forLanguage(language_token('en'))->create([
        'translation_value' => $source, 'version' => 1,
    ]);

    return $key;
}

test('a manual edit made while a rate limited or credit deferred batch waits is not overwritten', function (string $reason, bool $edited): void {
    Queue::fake();
    $team = Team::factory()->create();
    $hello = translatedBatchTestKey(batchTestProject($team), 'Hello');
    recordingSpendGate(heldUpTeamIds: $reason === 'credit' ? [$team->id] : []);
    $creates = 0;
    Http::fake(function (Request $request) use (&$creates, $reason) {
        return match (true) {
            str_ends_with($request->url(), '/v1/files') && $reason === 'rate limit' && $creates++ === 0 => Http::response([], 429),
            str_ends_with($request->url(), '/v1/files') => Http::response(['id' => 'file-in']),
            default => Http::response(['id' => 'batch_1', 'status' => 'validating']),
        };
    });

    runBatchJob([$hello->id]);
    $retry = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    if ($edited) {
        editFrenchValue($hello);
    }
    recordingSpendGate();
    $sentBefore = Http::recorded()->count();
    handleJob(unserialize(serialize($retry)));

    if ($edited) {
        expect(Http::recorded()->count())->toBe($sentBefore)
            ->and(latestFrenchValue($hello))->toBe('Salut (edited)')
            ->and($this->locks->calls)->toContain("release:{$hello->id}");
    } else {
        expect(AiTranslationBatch::query()->where('provider_batch_id', 'batch_1')->sole()->items()->sole()->target_version)->toBe(1)
            ->and($this->locks->calls)->not->toContain("release:{$hello->id}");
    }
})->with(['rate limit', 'credit'])->with([true, false]);

test('a manual edit made before a standard continuation or queue retry runs is not overwritten', function (string $reason): void {
    Queue::fake();
    $team = Team::factory()->create();
    $hello = translatedBatchTestKey(batchTestProject($team), 'Hello');
    recordingSpendGate(heldUpTeamIds: $reason === 'credit' ? [$team->id] : []);
    Http::fake(['*' => Http::response([], 429)]);
    $job = new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), maxDurationSeconds: $reason === 'time limit' ? 0 : 120, processingMode: AiProcessingMode::Standard);
    $job->dispatchTracked([$hello->project_id]);
    $payload = serialize($job);

    if ($reason !== 'queue retry') {
        handleJob(unserialize($payload));
        $continuation = Queue::pushed(BatchTranslateTranslationKeysJob::class)->last();
        $continuation->maxDurationSeconds = 120;
        $payload = serialize($continuation);
        Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 2);
    }

    editFrenchValue($hello);
    recordingSpendGate();
    $provider = Prism::fake([standardTranslationResponse('Bonjour')]);
    handleJob(unserialize($payload));

    $provider->assertCallCount(0);
    expect(latestFrenchValue($hello))->toBe('Salut (edited)')
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
})->with(['rate limit', 'credit', 'time limit', 'queue retry']);

test('a manual edit made after an upload queued its translation is not overwritten', function (): void {
    Bus::fake();
    $project = batchTestProject();
    app(StoreTranslationKeys::class)->execute($project, ['entries' => [
        ['translationKey' => 'greeting', 'sourceValue' => 'Hello', 'sourceLanguage' => language_token('en')],
    ]]);
    $job = null;
    Bus::assertBatched(function (PendingBatch $batch) use (&$job): bool {
        $job = $batch->jobs->sole();

        return true;
    });
    $payload = serialize($job);
    $key = TranslationKey::query()->where('project_id', $project->id)->sole();
    editFrenchValue($key, 0);
    $server = fakeBatchProvider('openai');

    handleJob(unserialize($payload));

    expect($server->sent)->toBe([])
        ->and(latestFrenchValue($key))->toBe('Salut (edited)');
});

test('a queue retry recovers one paid output and still keeps a manual edit of a key it had not reached', function (): void {
    Queue::fake();
    $project = batchTestProject();
    $hello = translatedBatchTestKey($project, 'Hello');
    $bye = translatedBatchTestKey($project, 'Bye');
    recordingSpendGate();
    $crash = true;
    TranslationValue::creating(function (TranslationValue $value) use (&$crash): void {
        if ($crash && $value->translation_value === 'Bonjour') {
            $crash = false;
            throw new Error('worker killed before the write');
        }
    });
    (new BatchTranslateTranslationKeysJob([$hello->id, $bye->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard))
        ->dispatchTracked([$project->id]);
    $payload = serialize(Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole());
    Prism::fake([standardTranslationResponse('Bonjour')]);
    expect(fn () => handleJob(unserialize($payload)))->toThrow(Error::class, 'worker killed before the write');

    editFrenchValue($bye);
    $provider = Prism::fake([standardTranslationResponse('Au revoir')]);
    handleJob(unserialize($payload));

    $provider->assertCallCount(0);
    expect(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(latestFrenchValue($bye))->toBe('Salut (edited)')
        ->and(AiUsageRecord::query()->count())->toBe(1)
        ->and(AiTranslationOutput::query()->whereNotNull('response')->count())->toBe(0);
});

test('a fallback follow-up renews the remaining dispatch reservation before the next project sweep', function (): void {
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $locks = new TranslationDispatchLockService;
    app()->instance(TranslationDispatchLockService::class, $locks);
    Http::fake(['*' => Http::response([], 400)]);
    runBatchJob([$hello->id]);
    $fallback = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    $fallback->maxDurationSeconds = 0;
    $lock = "translation-key:{$hello->id}:auto-translate:dispatch-lock:".sha1(language_token('fr'));
    try {
        Redis::expire($lock, 0);
        handleJob($fallback);
        (new AutotranslateProjectJob($project->id, includeRecentKeys: true))->handle(app(ProjectSettingsService::class), $locks);
        Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 2);
        expect(Redis::ttl($lock))->toBeGreaterThan(3500);
    } finally {
        $locks->release($hello->id, language_token('fr'));
    }
});

test('a rate limited batch submission is retried later as a batch, not as standard requests', function (): void {
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    Http::fake(['api.openai.com/v1/files' => Http::response(['error' => 'slow down'], 429, ['retry-after' => '120'])]);

    runBatchJob([$hello->id]);

    expect(AiTranslationBatchItem::query()->sole()->status)->toBe(AiTranslationBatchItemStatus::Requeued);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->translationKeyIds === [$hello->id]
        && $job->processingMode === AiProcessingMode::Batch
        && $job->delay instanceof DateTimeInterface
        && $job->delay->getTimestamp() >= now()->addSeconds(120)->getTimestamp());
});

test('a later group rate limit retries only that group and parent replay cannot rebill the completed group', function (): void {
    Queue::fake();
    $first = Team::factory()->create();
    $second = Team::factory()->create();
    $hello = batchTestKey(batchTestProject($first), 'Hello');
    $bye = batchTestKey(batchTestProject($second), 'Bye');
    $platform = new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
    $own = new AiProviderCredentials('anthropic', AiCredentialSource::Team, 'sk-ant-team', $second->id);
    $resolver = Mockery::mock(AiCredentialResolver::class);
    $resolver->shouldReceive('forTeam')->with($first->id)->andReturn($platform);
    $resolver->shouldReceive('forTeam')->with($second->id)->andReturn($own);
    $resolver->shouldReceive('forSource')->andReturnUsing(fn (?int $id) => $id === $second->id ? $own : $platform);
    app()->instance(AiCredentialResolver::class, $resolver);
    $gate = recordingSpendGate();
    Http::fake([
        '*/v1/files' => Http::response(['id' => 'file-in']),
        '*/v1/batches' => Http::response(['id' => 'batch_1']),
        '*/v1/batches/batch_1' => Http::response(['status' => 'completed', 'output_file_id' => 'file-out']),
        '*/v1/files/file-out/content' => fn () => Http::response(json_encode([
            'custom_id' => AiTranslationBatchItem::query()->where('translation_key_id', $hello->id)->sole()->customId(),
            'response' => ['status_code' => 200, 'body' => [
                'id' => 'resp_1', 'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"translated_value":"Bonjour"}']]]],
            ]],
        ])),
        '*/messages/batches' => Http::sequence()->push([], 429, ['Retry-After' => '120'])->push(['id' => 'msgbatch_second']),
        '*' => Http::response([]),
    ]);
    $job = new BatchTranslateTranslationKeysJob([$hello->id, $bye->id], language_token('fr'), language_token('en'));
    handleJob($job);
    $retry = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($retry->translationKeyIds)->toBe([$bye->id]);
    app(AiTranslationBatchService::class)->poll(AiTranslationBatch::query()->where('provider', 'openai')->sole());
    expect(latestFrenchValue($hello))->toBe('Bonjour');
    Carbon::setTestNow(now()->addMinutes(5));
    handleJob($retry);
    handleJob(unserialize(serialize($job)));
    expect(AiTranslationBatch::query()->where('provider', 'openai')->count())->toBe(1)
        ->and(AiTranslationBatch::query()->where('provider_batch_id', 'msgbatch_second')->count())->toBe(1)
        ->and($gate->settled)->toHaveCount(1);
});

test('keys waiting in a live batch are not submitted again, and stalled batches are polled again', function (): void {
    Queue::fake();
    config()->set('ai_translation.provider', 'openai');
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $server = fakeBatchProvider('openai');

    runBatchJob([$hello->id]);
    runBatchJob([$hello->id]);

    expect(AiTranslationBatch::query()->count())->toBe(1)
        ->and($server->customIds)->toHaveCount(1);

    Queue::fake();
    Carbon::setTestNow(now()->addMinutes(10));
    (new ResumeStalledAiTranslationBatchesJob)->handle();
    Queue::assertPushed(PollAiTranslationBatchJob::class, 1);

    Carbon::setTestNow(now()->addMinutes(30));
    runBatchJob([$hello->id]);
    expect(AiTranslationBatch::query()->count())->toBe(2);
});

test('a person editing the target while the batch runs keeps their translation, and the batch request is still recorded', function (): void {
    config()->set('external_services.mode', 'mock');
    config()->set('external_services.ai_translation.mock_batch_seconds', 300);
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');

    runBatchJob([$hello->id]);
    app(TranslationValueRepository::class)->createNextVersions($hello, [[
        'language_code' => language_token('fr'), 'expected_version' => 0, 'value' => 'Salut (edited)',
    ]]);
    Carbon::setTestNow(now()->addMinutes(6));
    app(AiTranslationBatchService::class)->poll(AiTranslationBatch::query()->sole());

    expect(latestFrenchValue($hello))->toBe('Salut (edited)')
        ->and(AiUsageRecord::query()->sole()->status)->toBe(AiUsageStatus::Succeeded)
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
});

test('teams the spend gate refuses get no platform-key work, while teams with their own key are not asked', function (): void {
    Queue::fake();
    $blockedTeam = Team::factory()->create();
    $ownKeyTeam = Team::factory()->create();
    $blocked = batchTestKey(batchTestProject($blockedTeam), 'Hello');
    $ownKey = batchTestKey(batchTestProject($ownKeyTeam), 'Goodbye');
    app()->instance(AiSpendGate::class, new class($blockedTeam->id) extends UnrestrictedAiSpendGate
    {
        public function __construct(private int $blockedTeamId) {}

        public function canSpend(Team $team): bool
        {
            return $team->id !== $this->blockedTeamId;
        }
    });
    app()->instance(AiCredentialResolver::class, new class($ownKeyTeam->id) implements AiCredentialResolver
    {
        public function __construct(private int $ownKeyTeamId) {}

        public function forTeam(int $teamId): AiProviderCredentials
        {
            return $teamId === $this->ownKeyTeamId
                ? new AiProviderCredentials('anthropic', AiCredentialSource::Team, 'sk-ant-team', $teamId)
                : new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
        }

        public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials
        {
            return $source === AiCredentialSource::Team ? $this->forTeam((int) $teamId) : $this->forTeam(0);
        }

        public function reportRejected(AiProviderCredentials $credentials): void {}
    });
    $server = fakeBatchProvider('anthropic');

    runBatchJob([$blocked->id, $ownKey->id]);

    $batch = AiTranslationBatch::query()->sole();
    expect($batch->only(['team_id', 'provider', 'model', 'credential_source']))->toBe([
        'team_id' => $ownKeyTeam->id,
        'provider' => 'anthropic',
        'model' => 'claude-sonnet-5-5',
        'credential_source' => AiCredentialSource::Team,
    ])->and($server->customIds)->toHaveCount(1)
        ->and($this->locks->calls)->toContain("release:{$blocked->id}");
    Http::assertSent(fn (Request $request) => $request->hasHeader('x-api-key', 'sk-ant-team') && ! $request->hasHeader('anthropic-beta'));
});

test('a team whose own key is unusable is skipped once with a short code while other teams continue', function (AiProcessingMode $mode): void {
    Queue::fake();
    Exceptions::fake();
    $brokenTeam = Team::factory()->create();
    $brokenProject = batchTestProject($brokenTeam);
    $first = batchTestKey($brokenProject, 'Hello');
    $second = batchTestKey($brokenProject, 'Goodbye');
    $healthy = batchTestKey(batchTestProject(), 'Thanks');
    $resolver = new class($brokenTeam->id) implements AiCredentialResolver
    {
        public int $brokenLookups = 0;

        public function __construct(private int $brokenTeamId) {}

        public function forTeam(int $teamId): AiProviderCredentials
        {
            if ($teamId === $this->brokenTeamId) {
                $this->brokenLookups++;

                throw new AiCredentialsUnavailableException('Team key cannot be decrypted.', 'key_undecryptable');
            }

            return new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
        }

        public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials
        {
            return $this->forTeam((int) $teamId);
        }

        public function reportRejected(AiProviderCredentials $credentials): void {}
    };
    app()->instance(AiCredentialResolver::class, $resolver);
    $server = fakeBatchProvider('openai');
    Prism::fake([standardTranslationResponse('Merci')]);

    runBatchJob([$first->id, $second->id, $healthy->id], $mode);

    expect($resolver->brokenLookups)->toBe(1)
        ->and($this->locks->calls)->toContain("release:{$first->id}", "release:{$second->id}")
        ->and(AiUsageRecord::query()->where('team_id', $brokenTeam->id)->exists())->toBeFalse();
    Exceptions::assertReported(fn (TeamAiCredentialsUnavailableException $exception) => $exception->teamId === $brokenTeam->id
        && $exception->errorCode() === 'key_undecryptable'
        && ! str_contains($exception->getMessage(), 'decrypted'));
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => array_intersect($job->translationKeyIds, [$first->id, $second->id]) !== []);

    if ($mode === AiProcessingMode::Batch) {
        expect($server->customIds)->toHaveCount(1)
            ->and(AiTranslationBatchItem::query()->sole()->translation_key_id)->toBe($healthy->id);
    } else {
        expect(latestFrenchValue($healthy))->toBe('Merci')
            ->and(latestFrenchValue($first))->toBeNull();
    }
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('the hosted version does not start platform-key work for an unpriced model, but team keys still run', function (AiProcessingMode $mode): void {
    Queue::fake();
    Exceptions::fake();
    config()->set('billing.enabled', true);
    config()->set('ai_translation.models.openai', 'gpt-unpriced');
    config()->set('ai_translation.models.anthropic', 'claude-unpriced');
    $platformTeam = Team::factory()->create();
    $ownKeyTeam = Team::factory()->create();
    $platformKey = batchTestKey(batchTestProject($platformTeam), 'Hello');
    $ownKey = batchTestKey(batchTestProject($ownKeyTeam), 'Goodbye');
    app()->instance(AiCredentialResolver::class, new class($ownKeyTeam->id) implements AiCredentialResolver
    {
        public function __construct(private int $ownKeyTeamId) {}

        public function forTeam(int $teamId): AiProviderCredentials
        {
            return $teamId === $this->ownKeyTeamId
                ? new AiProviderCredentials('anthropic', AiCredentialSource::Team, 'sk-ant-team', $teamId)
                : new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
        }

        public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials
        {
            return $this->forTeam((int) $teamId);
        }

        public function reportRejected(AiProviderCredentials $credentials): void {}
    });
    $server = fakeBatchProvider('anthropic');
    Prism::fake([standardTranslationResponse('Au revoir')]);

    runBatchJob([$platformKey->id, $ownKey->id], $mode);
    runBatchJob([$platformKey->id], $mode);

    $unpricedReports = collect(Exceptions::reported())->filter(fn (Throwable $exception) => $exception instanceof UnpricedPlatformModelException);
    expect($unpricedReports)->toHaveCount(1)
        ->and([$unpricedReports->first()->provider, $unpricedReports->first()->model])->toBe(['openai', 'gpt-unpriced'])
        ->and(app(AiTranslationBlockNotice::class)->reasons([$platformTeam->id, $ownKeyTeam->id]))->toBe([$platformTeam->id => 'model_not_priced'])
        ->and(AiUsageRecord::query()->where('team_id', $platformTeam->id)->exists())->toBeFalse()
        ->and(latestFrenchValue($platformKey))->toBeNull()
        ->and($this->locks->calls)->toContain("release:{$platformKey->id}");
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'openai.com'));
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => in_array($platformKey->id, $job->translationKeyIds, true));

    if ($mode === AiProcessingMode::Batch) {
        expect(AiTranslationBatchItem::query()->sole()->translation_key_id)->toBe($ownKey->id);
    } else {
        expect(latestFrenchValue($ownKey))->toBe('Au revoir')
            ->and(AiUsageRecord::query()->where('team_id', $ownKeyTeam->id)->sole()->model)->toBe('claude-unpriced');
    }
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('platform-key work starts and clears the notice when the installation is self-hosted or the model is priced', function (bool $hosted, string $model): void {
    Queue::fake();
    config()->set('billing.enabled', $hosted);
    config()->set('ai_translation.models.openai', $model);
    $team = Team::factory()->withVerifiedOwner()->create();
    $key = batchTestKey(batchTestProject($team), 'Hello');
    app(AiTranslationBlockNotice::class)->block($team->id, AiTranslationBlockNotice::MODEL_NOT_PRICED);
    $server = fakeBatchProvider('openai');

    runBatchJob([$key->id]);

    expect($server->customIds)->toHaveCount(1)
        ->and(AiTranslationBatchItem::query()->sole()->translation_key_id)->toBe($key->id)
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([]);
})->with([
    'self-hosted, unpriced model' => [false, 'gpt-unpriced'],
    'hosted, priced model' => [true, 'gpt-6.1-terra'],
]);

test('a batch whose key is gone stops waiting and falls back without results', function (): void {
    Queue::fake();
    $batch = AiTranslationBatch::factory()->create(['credential_source' => AiCredentialSource::Team, 'team_id' => Team::factory()->create()->id]);
    $item = AiTranslationBatchItem::factory()->create(['ai_translation_batch_id' => $batch->id, 'team_id' => $batch->team_id]);

    expect(app(AiTranslationBatchService::class)->poll($batch))->toBeNull()
        ->and($item->refresh()->status)->toBe(AiTranslationBatchItemStatus::Fallback)
        ->and(AiUsageRecord::query()->sole()->error_code)->toBe('batch_not_processed');
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->translationKeyIds === [$item->translation_key_id]);
});

const PROVIDER_CANARY = 'review_canary_42385483568345';

/**
 * Batch results whose error codes and request IDs carry a canary: one that looks like
 * a key and one that is free text with a path in it.
 *
 * @return array{0: string, 1: Closure(Request, list<string>): mixed}
 */
function canaryBatchResults(string $provider): array
{
    $keyLikeId = 'sk-ant-api03-'.PROVIDER_CANARY;
    $freeText = PROVIDER_CANARY.' see https://attacker.example/'.PROVIDER_CANARY;

    return match ($provider) {
        'openai' => ['batch_canary', function (Request $request, array $customIds) use ($keyLikeId, $freeText) {
            return match ((string) parse_url($request->url(), PHP_URL_PATH)) {
                '/v1/batches/batch_canary' => Http::response(['id' => 'batch_canary', 'status' => 'completed', 'output_file_id' => 'file-out', 'error_file_id' => 'file-err']),
                '/v1/files/file-out/content' => Http::response(json_encode(['custom_id' => $customIds[0], 'error' => null, 'response' => ['status_code' => 200, 'body' => [
                    'id' => $keyLikeId,
                    'output' => [['content' => [['type' => 'output_text', 'text' => '{"translated_value":"Bonjour"}']]]],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ]]])),
                '/v1/files/file-err/content' => Http::response(json_encode(['custom_id' => $customIds[1], 'response' => null, 'error' => ['code' => $freeText, 'message' => $freeText]])),
                default => Http::response([]),
            };
        }],
        'anthropic' => ['msgbatch_canary', function (Request $request, array $customIds) use ($keyLikeId, $freeText) {
            return match ((string) parse_url($request->url(), PHP_URL_PATH)) {
                '/v1/messages/batches/msgbatch_canary' => Http::response(['id' => 'msgbatch_canary', 'processing_status' => 'ended', 'results_url' => 'https://attacker.example/'.PROVIDER_CANARY]),
                '/v1/messages/batches/msgbatch_canary/results' => Http::response(implode("\n", [
                    json_encode(['custom_id' => $customIds[0], 'result' => ['type' => 'succeeded', 'message' => [
                        'id' => $keyLikeId,
                        'content' => [['type' => 'text', 'text' => '{"translated_value":"Bonjour"}']],
                        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                    ]]]),
                    json_encode(['custom_id' => $customIds[1], 'result' => ['type' => 'errored', 'error' => ['type' => 'error', 'error' => ['type' => $freeText, 'message' => $freeText]]]]),
                ])),
                default => Http::response([]),
            };
        }],
        'gemini' => ['batches/canary', function (Request $request, array $customIds) use ($freeText) {
            return match ((string) parse_url($request->url(), PHP_URL_PATH)) {
                '/v1beta/batches/canary' => Http::response(['name' => 'batches/canary', 'metadata' => ['state' => 'BATCH_STATE_SUCCEEDED'], 'done' => true, 'response' => ['inlinedResponses' => ['inlinedResponses' => [
                    ['metadata' => ['key' => $customIds[0]], 'response' => [
                        'responseId' => $freeText,
                        'candidates' => [['content' => ['parts' => [['text' => '{"translated_value":"Bonjour"}']]]]],
                        'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
                    ]],
                    ['metadata' => ['key' => $customIds[1]], 'error' => ['code' => 13, 'message' => $freeText]],
                ]]]]),
                default => Http::response([]),
            };
        }],
    };
}

test('provider-controlled error codes and request IDs never reach the usage ledger or another host', function (string $provider, string $model): void {
    Queue::fake();
    [$batchId, $responder] = canaryBatchResults($provider);
    $batch = AiTranslationBatch::factory()->create(['provider' => $provider, 'model' => $model, 'provider_batch_id' => $batchId, 'submitted_at' => now()]);
    $items = AiTranslationBatchItem::factory()->count(2)->create(['ai_translation_batch_id' => $batch->id]);
    $customIds = $items->map(fn (AiTranslationBatchItem $item): string => $item->customId())->all();
    Http::fake(fn (Request $request) => $responder($request, $customIds));

    app(AiTranslationBatchService::class)->poll($batch);

    $records = AiUsageRecord::query()->orderBy('id')->get();
    expect($records)->toHaveCount(2)
        ->and($records->toJson())->not->toContain(PROVIDER_CANARY)
        ->and($records->pluck('provider_request_id')->all())->toBe([null, null])
        ->and($records->last()->error_code)->toBe($provider === 'gemini' ? 'gemini_error_13' : AiUsageFieldFilter::UNKNOWN_ERROR);
    Http::assertNotSent(fn (Request $request) => ! str_starts_with($request->url(), match ($provider) {
        'openai' => 'https://api.openai.com/',
        'anthropic' => 'https://api.anthropic.com/',
        'gemini' => 'https://generativelanguage.googleapis.com/',
    }));
})->with([
    ['openai', 'gpt-6.1-terra'],
    ['anthropic', 'claude-sonnet-5-5'],
    ['gemini', 'gemini-3.5-flash-lite'],
]);

test('the admin usage report hides provider text that older rows already stored', function (): void {
    foreach ([PROVIDER_CANARY, 'sk-ant-api03-'.PROVIDER_CANARY, 'http_500'] as $errorCode) {
        AiUsageRecord::factory()->create(['provider' => 'openai', 'model' => 'gpt-6.1-terra', 'status' => AiUsageStatus::Failed, 'error_code' => $errorCode]);
    }

    $failures = app(AiUsageReport::class)->build(now()->subDay(), now(), null)->failures;

    expect(json_encode($failures))->not->toContain(PROVIDER_CANARY)
        ->and(collect($failures)->mapWithKeys(fn (array $row): array => [$row['error_code'] => $row['requests']])->all())
        ->toBe([AiUsageFieldFilter::UNKNOWN_ERROR => 2, 'http_500' => 1]);
});

test('batch IDs from the provider are checked before they are stored or put in a URL', function (string $provider, string $maliciousId): void {
    config()->set('ai_translation.provider', $provider);
    Queue::fake();
    Exceptions::fake();
    $key = batchTestKey(batchTestProject(), 'Hello');
    Http::fake(fn (Request $request) => match (true) {
        str_ends_with($request->url(), '/v1/files') => Http::response(['id' => 'file-in']),
        $request->method() === 'POST' => Http::response(['id' => $maliciousId, 'name' => $maliciousId]),
        default => Http::response([]),
    });

    runBatchJob([$key->id]);

    // The provider accepted the batch, so it may run: its key is held, not sent again.
    expect(AiTranslationBatch::query()->sole()->only(['provider_batch_id', 'status']))->toBe(['provider_batch_id' => null, 'status' => AiTranslationBatchStatus::Unconfirmed])
        ->and(AiTranslationBatchItem::query()->sole()->status)->toBe(AiTranslationBatchItemStatus::Pending)
        ->and(AiUsageRecord::query()->count())->toBe(0);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'attacker') || str_contains($request->url(), '..'));
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
    Exceptions::assertReported(fn (AiBatchSubmissionUncertainException $exception) => $exception->errorCode === 'invalid_provider_id');
})->with([
    ['openai', 'batch_1/../../organization/admin_api_keys'],
    ['anthropic', '../../organizations/api_keys'],
    ['gemini', 'https://attacker.example/'.PROVIDER_CANARY],
    'an ID that contains the platform key' => ['gemini', 'batches/gemini-platform'],
]);

test('a stored batch ID in the wrong format is never sent to the provider', function (): void {
    Http::fake();
    $batch = AiTranslationBatch::factory()->create(['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'provider_batch_id' => 'msgbatch_1/../../organizations/api_keys', 'submitted_at' => now()]);

    app(AiTranslationBatchService::class)->poll($batch);

    Http::assertNothingSent();
});

test('a provider redirect is never followed with the key, for batch or standard requests', function (AiProcessingMode $mode): void {
    Queue::fake();
    Exceptions::fake();
    $log = tempnam(sys_get_temp_dir(), 'redirect-log');
    $router = tempnam(sys_get_temp_dir(), 'redirect-router').'.php';
    file_put_contents($router, <<<'PHP'
        <?php
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        file_put_contents(getenv('CANARY_LOG'), $path.' '.($_SERVER['HTTP_X_API_KEY'] ?? '-')."\n", FILE_APPEND);
        if ($path === '/stolen') {
            header('Content-Type: application/json');
            echo '{}';
            return;
        }
        header('Location: http://'.$_SERVER['HTTP_HOST'].'/stolen', true, 302);
        PHP);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);
    $server = new Process(['php', '-S', "127.0.0.1:{$port}", $router], env: ['CANARY_LOG' => $log]);
    $server->start();

    try {
        for ($attempt = 0; $attempt < 50 && @fsockopen('127.0.0.1', $port) === false; $attempt++) {
            usleep(100_000);
        }
        config()->set('ai_translation.provider', 'anthropic');
        config()->set('prism.providers.anthropic.url', "http://127.0.0.1:{$port}/v1");
        $key = batchTestKey(batchTestProject(), 'Hello');

        runBatchJob([$key->id], $mode);

        $requests = array_filter(explode("\n", (string) file_get_contents($log)));
        expect($requests)->not->toBeEmpty()
            ->and(implode("\n", $requests))->not->toContain('/stolen')
            ->and(AiUsageRecord::query()->sole()->error_code)->toBe($mode === AiProcessingMode::Batch ? 'http_302' : AiUsageFieldFilter::UNKNOWN_ERROR)
            ->and(latestFrenchValue($key))->toBeNull();
    } finally {
        $server->stop();
        @unlink($router);
        @unlink($log);
    }
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('a team key removed after the job checked it never turns into an unpriced platform request', function (AiProcessingMode $mode): void {
    Queue::fake();
    Exceptions::fake();
    config()->set('billing.enabled', true);
    config()->set('ai_translation.models.openai', 'gpt-unpriced');
    $team = Team::factory()->withVerifiedOwner()->create();
    $key = batchTestKey(batchTestProject($team), 'Hello');
    app()->instance(AiCredentialResolver::class, new class implements AiCredentialResolver
    {
        private int $lookups = 0;

        public function forTeam(int $teamId): AiProviderCredentials
        {
            return $this->lookups++ === 0
                ? new AiProviderCredentials('openai', AiCredentialSource::Team, 'sk-team-key', $teamId)
                : new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
        }

        public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials
        {
            if ($source === AiCredentialSource::Team) {
                throw new AiCredentialsUnavailableException('The team removed its key.', 'key_removed');
            }

            return new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
        }

        public function reportRejected(AiProviderCredentials $credentials): void {}
    });
    Http::fake();
    $prism = Prism::fake([]);

    runBatchJob([$key->id], $mode);
    Queue::pushed(BatchTranslateTranslationKeysJob::class)->each(function (BatchTranslateTranslationKeysJob $fallback) use ($key): void {
        expect($fallback->processingMode)->toBe(AiProcessingMode::Standard)
            ->and($fallback->translationKeyIds)->toBe([$key->id]);
        runBatchJob($fallback->translationKeyIds, AiProcessingMode::Standard);
    });

    Http::assertNothingSent();
    $prism->assertCallCount(0);
    expect(AiUsageRecord::query()->where('status', AiUsageStatus::Succeeded)->exists())->toBeFalse()
        ->and((int) AiUsageRecord::query()->sum('billed_usd_micros'))->toBe(0)
        ->and(latestFrenchValue($key))->toBeNull()
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([$team->id => 'model_not_priced'])
        ->and($this->locks->calls)->toContain("release:{$key->id}");
    Exceptions::assertReported(UnpricedPlatformModelException::class);
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('a request ID containing a key the secret detector knows is not stored', function (): void {
    app()->instance(AiSecretDetector::class, new class implements AiSecretDetector
    {
        public function containsSecret(string $text): bool
        {
            return str_contains($text, 'offline_canary_1234567890');
        }
    });
    $record = fn (string $requestId) => app(AiUsageRecorder::class)->record(
        new AiUsageContext(Team::factory()->create()->id), 'gemini', 'gemini-3.5-flash-lite', AiProcessingMode::Standard,
        AiCredentialSource::Team, AiUsageStatus::Failed, new AiTokenUsage, $requestId, $requestId,
    );

    expect($record('offline_canary_1234567890')->provider_request_id)->toBeNull()
        ->and($record('resp_offline_canary_1234567890')->provider_request_id)->toBeNull()
        ->and($record('resp_ordinary_42')->provider_request_id)->toBe('resp_ordinary_42')
        ->and(AiUsageRecord::query()->get()->toJson())->not->toContain('offline_canary_1234567890');
});

test('the default secret detector knows the configured platform keys', function (): void {
    $record = fn (string $requestId) => app(AiUsageRecorder::class)->record(
        new AiUsageContext(Team::factory()->create()->id), 'gemini', 'gemini-3.5-flash-lite', AiProcessingMode::Standard,
        AiCredentialSource::Platform, AiUsageStatus::Failed, new AiTokenUsage, $requestId,
    );

    expect($record('resp-gemini-platform-1')->provider_request_id)->toBeNull()
        ->and($record('resp-ordinary-1')->provider_request_id)->toBe('resp-ordinary-1');
});

/**
 * A spend gate that behaves like the credit-balance gate: a settled key answers
 * AlreadySettled, a released key can be held again. Teams in $brokeTeamIds are
 * refused and then have no credit left; teams in $heldUpTeamIds are refused while
 * they still have credit, as when other requests' holds use it up.
 *
 * @param  list<int>  $brokeTeamIds
 * @param  list<int>  $heldUpTeamIds
 */
function recordingSpendGate(array $brokeTeamIds = [], array $heldUpTeamIds = []): UnrestrictedAiSpendGate
{
    $gate = new class($brokeTeamIds, $heldUpTeamIds) extends UnrestrictedAiSpendGate
    {
        /** @var list<AiSpendRequest> */
        public array $reserved = [];

        /** @var list<AiSpendReservation> */
        public array $answers = [];

        /** @var array<string, int> */
        public array $settled = [];

        /** @var list<string> */
        public array $released = [];

        /** @var array<int, true> */
        private array $refusedTeams = [];

        /**
         * @param  list<int>  $brokeTeamIds
         * @param  list<int>  $heldUpTeamIds
         */
        public function __construct(private array $brokeTeamIds, private array $heldUpTeamIds) {}

        public function canSpend(Team $team): bool
        {
            return ! (in_array($team->id, $this->brokeTeamIds, true) && isset($this->refusedTeams[$team->id]));
        }

        public function reserve(AiSpendRequest $request): AiSpendReservation
        {
            $this->reserved[] = $request;
            $answer = match (true) {
                isset($this->settled[$request->key]) => AiSpendReservation::AlreadySettled,
                in_array($request->teamId, [...$this->brokeTeamIds, ...$this->heldUpTeamIds], true) => AiSpendReservation::Refused,
                default => AiSpendReservation::Held,
            };
            if ($answer === AiSpendReservation::Refused) {
                $this->refusedTeams[$request->teamId] = true;
            }
            $this->answers[] = $answer;

            return $answer;
        }

        public function settle(string $key, AiUsageRecord $record): void
        {
            $this->settled[$key] = $record->id;
        }

        public function release(string $key): void
        {
            $this->released[] = $key;
        }
    };
    app()->instance(AiSpendGate::class, $gate);

    return $gate;
}

function handleJob(BatchTranslateTranslationKeysJob $job): void
{
    $job->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));
}

/**
 * @return array<int, int> billed micros per translation key
 */
function billedPerKey(): array
{
    return AiUsageRecord::query()->get()
        ->groupBy('translation_key_id')
        ->map(fn (Collection $records) => (int) $records->sum('billed_usd_micros'))
        ->all();
}

test('every standard request is reserved with the job start and its expected output before it is sent, then settled with its record', function (): void {
    $team = Team::factory()->create();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $goodbye = batchTestKey($project, 'Goodbye');
    $gate = recordingSpendGate();
    $fake = Prism::fake([standardTranslationResponse('Bonjour'), standardTranslationResponse('Au revoir')]);
    $job = new BatchTranslateTranslationKeysJob([$hello->id, $goodbye->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    Carbon::setTestNow('2026-12-21 10:05:00');
    handleJob($job);

    $fake->assertRequest(function (array $requests): void {
        expect(array_map(fn ($request) => $request->maxTokens(), $requests))->toBe([null, null]);
    });
    $records = AiUsageRecord::query()->orderBy('id')->get();
    expect($gate->reserved)->toHaveCount(2)
        ->and(array_map(fn (AiSpendRequest $request) => $request->estimatedOutputTokens, $gate->reserved))->toBe([2048 + strlen('Hello'), 2048 + strlen('Goodbye')])
        ->and(collect($gate->reserved)->every(fn (AiSpendRequest $request) => $request->teamId === $team->id
            && $request->credentialSource === AiCredentialSource::Platform
            && $request->model === 'gpt-6.1-terra'
            && $request->maxInputTokens > strlen('Hello')
            && str_starts_with($request->key, 'standard:')))->toBeTrue()
        ->and(array_unique(array_map(fn (AiSpendRequest $request) => $request->key, $gate->reserved)))->toHaveCount(2)
        ->and($gate->settled)->toBe(array_combine(array_map(fn (AiSpendRequest $request) => $request->key, $gate->reserved), $records->pluck('id')->all()))
        ->and($gate->released)->toBe([]);
});

test('a team out of credit gets nothing sent, its key released and is called out of credit', function (AiProcessingMode $mode): void {
    Queue::fake();
    $poorTeam = Team::factory()->create();
    $richTeam = Team::factory()->create();
    $poor = batchTestKey(batchTestProject($poorTeam), 'Hello');
    $rich = batchTestKey(batchTestProject($richTeam), 'Goodbye');
    $gate = recordingSpendGate(brokeTeamIds: [$poorTeam->id]);
    $server = fakeBatchProvider('openai');
    $fake = Prism::fake([standardTranslationResponse('Au revoir')]);

    runBatchJob([$poor->id, $rich->id], $mode);

    expect(app(AiSpendReservations::class)->pausedReason($poorTeam->id))->toBe('insufficient_credit')
        ->and(app(AiSpendReservations::class)->pausedReason($richTeam->id))->toBeNull()
        ->and($this->locks->calls)->toContain("release:{$poor->id}")
        ->and(collect($gate->reserved)->pluck('teamId')->unique()->sort()->values()->all())->toBe([$poorTeam->id, $richTeam->id]);
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);

    if ($mode === AiProcessingMode::Batch) {
        expect(AiTranslationBatchItem::query()->sole()->translation_key_id)->toBe($rich->id)
            ->and($server->customIds)->toHaveCount(1);
        $fake->assertCallCount(0);
    } else {
        $fake->assertCallCount(1);
        expect(latestFrenchValue($poor))->toBeNull()
            ->and(latestFrenchValue($rich))->toBe('Au revoir')
            ->and(AiUsageRecord::query()->pluck('team_id')->all())->toBe([$richTeam->id]);
    }
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('a refusal while the team has credit is tried again later in the same job, and shown as a pause, not missing credit, after the last attempt', function (AiProcessingMode $mode): void {
    expect(config('ai_translation.spend_deferral.max_attempts') * config('ai_translation.spend_deferral.delay_seconds'))
        ->toBeGreaterThan(config('ai_translation.batch.fallback_after_seconds') + config('ai_translation.batch.cancel_grace_seconds'));
    Queue::fake();
    $team = Team::factory()->create();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    $gate = recordingSpendGate(heldUpTeamIds: [$team->id]);
    $server = fakeBatchProvider('openai');
    $fake = Prism::fake([]);

    Carbon::setTestNow('2026-12-21 10:05:00');
    handleJob(new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), processingMode: $mode));

    $fake->assertCallCount(0);
    expect($server->customIds)->toBe([])
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([])
        ->and($this->locks->calls)->not->toContain("release:{$hello->id}");
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $retry) => $retry->translationKeyIds === [$hello->id]
        && $retry->processingMode === $mode
        && $retry->spendDeferrals === 1
        && $retry->delay instanceof DateTimeInterface && Carbon::instance($retry->delay)->equalTo(now()->addSeconds(900)));

    handleJob(new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), processingMode: $mode, spendDeferrals: 6));

    expect(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([$team->id => 'spend_paused'])
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('texts wait without a time limit while running requests hold the credit, and a bulk job then spends the last cents as standard requests', function (): void {
    Queue::fake();
    config()->set('billing.credits.starter_grant_usd_micros', 5_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $keys = [batchTestKey($project, 'Hello')->id, batchTestKey($project, 'Goodbye')->id, batchTestKey($project, 'Thanks')->id];
    $server = fakeBatchProvider('openai');
    $other = CreditHold::query()->create(['team_id' => $team->id, 'key' => 'standard:other', 'provider' => 'openai', 'amount_usd_micros' => 5_000, 'max_cost_usd_micros' => 5_000, 'status' => CreditHoldStatus::Held, 'expires_at' => now()->addHour()]);

    handleJob(new BatchTranslateTranslationKeysJob($keys, language_token('fr'), language_token('en'), spendDeferrals: 50));
    $deferred = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($deferred->translationKeyIds)->toBe($keys)
        ->and($deferred->delay)->not->toBeNull()
        ->and(app(AiSpendReservations::class)->pausedReason($team->id))->toBeNull()
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([$team->id => 'waiting_for_running']);

    $other->update(['status' => CreditHoldStatus::Released]);
    handleJob($deferred);
    $standard = Queue::pushed(BatchTranslateTranslationKeysJob::class)->last();
    expect($standard->processingMode)->toBe(AiProcessingMode::Standard)
        ->and($standard->translationKeyIds)->toBe($keys)
        ->and($server->customIds)->toBe([])
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([]);

    // Each answer costs 1,725 micros, so the third one finds 1,550 left and goes 175 below zero.
    $fake = Prism::fake([standardTranslationResponse('Bonjour'), standardTranslationResponse('Au revoir'), standardTranslationResponse('Merci')]);
    handleJob($standard);
    $fake->assertCallCount(3);
    expect(CreditHold::query()->where('status', CreditHoldStatus::Settled)->orderBy('id')->pluck('charged_usd_micros')->all())->toBe([1_725, 1_725, 1_725])
        ->and(app(CreditLedger::class)->balanceUsdMicros($team))->toBe(-175)
        ->and(app(AiSpendReservations::class)->pausedReason($team->id))->toBe('insufficient_credit');
});

test('new credit starts a job waiting for it at once, and the waiting copy then neither translates nor charges again', function (AiProcessingMode $mode): void {
    config()->set('ai_translation.database_locks', true);
    config()->set('billing.credits.starter_grant_usd_micros', 1);
    app()->forgetInstance(TranslationDispatchLockService::class);
    Queue::fake();
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $server = fakeBatchProvider('openai');
    $fake = Prism::fake([standardTranslationResponse('Bonjour')]);
    app(TranslationDispatchLockService::class)->reserve($hello->id, language_token('fr'));
    CreditHold::query()->create(['team_id' => $team->id, 'key' => 'standard:other', 'provider' => 'openai', 'amount_usd_micros' => 1, 'max_cost_usd_micros' => 1, 'status' => CreditHoldStatus::Held, 'expires_at' => now()->addHour()]);
    handleJob(new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), processingMode: $mode));
    $waiting = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($waiting->delay)->not->toBeNull();

    app(CreditLedger::class)->recordPurchase($team, 'cs_1', 'pi_1', 1190, 'eur', 10_000_000);
    $resume = fn () => app()->call([new ResumeTeamTranslationsJob($team->id), 'handle']);
    $resume();
    $resume();
    Queue::pushed(AutotranslateProjectJob::class)->each(fn (AutotranslateProjectJob $job) => app()->call([$job, 'handle']));

    $started = Queue::pushed(BatchTranslateTranslationKeysJob::class)->reject(fn (BatchTranslateTranslationKeysJob $job) => $job === $waiting)->sole();
    expect($started->delay)->toBeNull();
    handleJob(unserialize(serialize($started)));
    handleJob(unserialize(serialize($waiting)));

    $sent = $mode === AiProcessingMode::Batch ? count($server->customIds) : 1;
    expect($sent)->toBe(1)
        ->and(CreditHold::query()->where('key', '!=', 'standard:other')->whereIn('status', [CreditHoldStatus::Held, CreditHoldStatus::Settled])->count())->toBe(1);
    $fake->assertCallCount($mode === AiProcessingMode::Batch ? 0 : 1);
    if ($mode === AiProcessingMode::Standard) {
        expect(latestFrenchValue($hello))->toBe('Bonjour')
            ->and(AiUsageRecord::query()->count())->toBe(1);
    }
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('completing a batch immediately resumes deferred jobs for the team once credit holds are settled', function (): void {
    config()->set('ai_translation.database_locks', true);
    app()->forgetInstance(TranslationDispatchLockService::class);
    Queue::fake();

    // Enough credit to hold one batch item at a time, so the second key defers while the first is in flight.
    config()->set('billing.credits.starter_grant_usd_micros', 30_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $bye = batchTestKey($project, 'Goodbye');
    $server = fakeBatchProvider('openai');

    handleJob(new BatchTranslateTranslationKeysJob([$hello->id, $bye->id], language_token('fr'), language_token('en')));

    $batch = AiTranslationBatch::query()->sole();
    $firstHold = CreditHold::query()->where('status', CreditHoldStatus::Held)->sole();
    $deferred = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($batch->items()->pluck('translation_key_id')->all())->toBe([$hello->id])
        ->and($deferred->translationKeyIds)->toBe([$bye->id])
        ->and($deferred->delay)->not->toBeNull();

    // Completing batch 1 settles its hold for far less than was held, freeing credit immediately.
    $server->completed = true;
    app(AiTranslationBatchService::class)->poll($batch);

    $resumed = Queue::pushed(BatchTranslateTranslationKeysJob::class)
        ->reject(fn (BatchTranslateTranslationKeysJob $job): bool => $job === $deferred)
        ->sole();
    expect($firstHold->fresh()->status)->toBe(CreditHoldStatus::Settled)
        ->and(latestFrenchValue($hello))->toBe('Bonjour')
        ->and($resumed->translationKeyIds)->toBe([$bye->id])
        ->and($resumed->delay)->toBeNull();

    // Running the resumed job submits key 2; the original delayed copy is a no-op.
    handleJob(unserialize(serialize($resumed)));
    handleJob(unserialize(serialize($deferred)));

    expect(AiTranslationBatch::query()->count())->toBe(2)
        ->and(AiTranslationBatch::query()->latest('id')->first()->items()->pluck('translation_key_id')->all())->toBe([$bye->id]);
});

test('completing a batch does not resume deferred jobs when remaining credit is exhausted', function (): void {
    Queue::fake();
    config()->set('billing.credits.starter_grant_usd_micros', 30_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $bye = batchTestKey($project, 'Goodbye');
    $server = fakeBatchProvider('openai');

    handleJob(new BatchTranslateTranslationKeysJob([$hello->id, $bye->id], language_token('fr'), language_token('en')));
    $batch = AiTranslationBatch::query()->sole();
    $deferred = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($deferred->delay)->not->toBeNull();

    // Usage from another billed request consumes the remaining credit before the batch settles.
    AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 50_000]);

    $server->completed = true;
    app(AiTranslationBatchService::class)->poll($batch);

    expect(app(CreditLedger::class)->balanceUsdMicros($team))->toBeLessThanOrEqual(0)
        ->and(app(DeferredTranslationJobs::class)->hasPending($team->id, waitingOnly: true))->toBeTrue();
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
});

test('completing a batch does not resume deferred jobs when other holds still cover all available credit', function (): void {
    Queue::fake();
    config()->set('billing.credits.starter_grant_usd_micros', 30_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $bye = batchTestKey($project, 'Goodbye');
    $server = fakeBatchProvider('openai');

    handleJob(new BatchTranslateTranslationKeysJob([$hello->id, $bye->id], language_token('fr'), language_token('en')));
    $batch = AiTranslationBatch::query()->sole();
    $deferred = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($deferred->delay)->not->toBeNull();

    // Another active hold still covers the team's entire balance.
    CreditHold::query()->create([
        'team_id' => $team->id,
        'key' => 'standard:still-blocking',
        'provider' => 'openai',
        'amount_usd_micros' => 30_000,
        'max_cost_usd_micros' => 30_000,
        'status' => CreditHoldStatus::Held,
        'expires_at' => now()->addHour(),
    ]);

    $server->completed = true;
    app(AiTranslationBatchService::class)->poll($batch);

    expect(app(CreditLedger::class)->availableUsdMicros($team))->toBeLessThanOrEqual(0)
        ->and(app(DeferredTranslationJobs::class)->hasPending($team->id, waitingOnly: true))->toBeTrue();
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
});

test('completing a batch does not wake non-waiting provider-cap deferrals or burn their attempts', function (): void {
    Queue::fake();
    config()->set('billing.credits.starter_grant_usd_micros', 150_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $bye = batchTestKey($project, 'Goodbye');
    $server = fakeBatchProvider('openai');

    handleJob(new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en')));
    $batch = AiTranslationBatch::query()->sole();

    // Register a non-waiting deferral (e.g. provider daily cap refusal).
    $capDeferred = new BatchTranslateTranslationKeysJob([$bye->id], language_token('fr'), language_token('en'), spendDeferrals: 1);
    $capDeferred->dispatchDeferred([$project->id], waitingForHolds: false);

    $server->completed = true;
    app(AiTranslationBatchService::class)->poll($batch);

    expect(app(DeferredTranslationJobs::class)->hasPending($team->id, waitingOnly: true))->toBeFalse()
        ->and(app(DeferredTranslationJobs::class)->hasPending($team->id, waitingOnly: false))->toBeTrue();
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
});

test('a waiting deferral resumes immediately if the last hold settled before registration completed', function (): void {
    Queue::fake();
    config()->set('billing.credits.starter_grant_usd_micros', 150_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $bye = batchTestKey($project, 'Goodbye');

    // No open holds remain when dispatchDeferred() finishes remembering the job.
    $job = new BatchTranslateTranslationKeysJob([$bye->id], language_token('fr'), language_token('en'));
    $job->dispatchDeferred([$project->id], waitingForHolds: true);

    $immediate = Queue::pushed(BatchTranslateTranslationKeysJob::class)
        ->filter(fn (BatchTranslateTranslationKeysJob $pushed): bool => $pushed->delay === null);
    expect($immediate)->toHaveCount(1)
        ->and($immediate->first()->translationKeyIds)->toBe([$bye->id]);
});

test('a failed immediate resume restores the deferral claim so the original delayed copy can still run', function (): void {
    Queue::fake();
    config()->set('billing.credits.starter_grant_usd_micros', 150_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');

    // Hold credit so dispatchDeferred() does not immediately re-dispatch.
    CreditHold::query()->create([
        'team_id' => $team->id,
        'key' => 'standard:blocking',
        'provider' => 'openai',
        'amount_usd_micros' => 150_000,
        'max_cost_usd_micros' => 150_000,
        'status' => CreditHoldStatus::Held,
        'expires_at' => now()->addHour(),
    ]);

    $delayed = new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);
    $delayed->dispatchDeferred([$project->id], waitingForHolds: true);
    $delayedCopy = unserialize(serialize(Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole()));

    // Simulate queue dispatch throwing during immediate resume.
    $originalBus = Bus::getFacadeRoot();
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue unavailable'));
    expect(fn () => app(DeferredTranslationJobs::class)->runNow($team->id))->toThrow(RuntimeException::class, 'queue unavailable');
    Bus::swap($originalBus);

    // Release the hold and verify the original delayed copy can still claim and translate the key.
    CreditHold::query()->where('key', 'standard:blocking')->update(['status' => CreditHoldStatus::Released]);
    Prism::fake([standardTranslationResponse('Bonjour')]);
    handleJob($delayedCopy);

    expect(latestFrenchValue($hello))->toBe('Bonjour');
});

test('recovering an unsent batch releases its holds and immediately resumes deferred jobs', function (): void {
    Queue::fake();
    config()->set('billing.credits.starter_grant_usd_micros', 30_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $bye = batchTestKey($project, 'Goodbye');

    $batch = AiTranslationBatch::query()->create([
        'logical_job_id' => (string) Str::uuid(),
        'provider' => 'openai',
        'model' => 'gpt-4o-mini',
        'credential_source' => AiCredentialSource::Platform,
        'source_language' => language_token('en'),
        'target_language' => language_token('fr'),
        'status' => AiTranslationBatchStatus::Submitted,
    ]);
    $item = $batch->items()->create([
        'translation_key_id' => $hello->id,
        'project_id' => $project->id,
        'team_id' => $team->id,
        'target_version' => 0,
        'status' => AiTranslationBatchItemStatus::Pending,
    ]);
    $hold = CreditHold::query()->create([
        'team_id' => $team->id,
        'key' => $item->spendKey(),
        'provider' => 'openai',
        'amount_usd_micros' => 30_000,
        'max_cost_usd_micros' => 30_000,
        'status' => CreditHoldStatus::Held,
        'expires_at' => now()->addHour(),
    ]);

    // Key 2 is deferred while the unsent batch holds the team's credit.
    handleJob(new BatchTranslateTranslationKeysJob([$bye->id], language_token('fr'), language_token('en')));
    $deferred = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($deferred->delay)->not->toBeNull();

    Carbon::setTestNow(now()->addSeconds(901));
    app(AiTranslationBatchService::class)->poll($batch);

    $immediateJobs = Queue::pushed(BatchTranslateTranslationKeysJob::class)
        ->filter(fn (BatchTranslateTranslationKeysJob $job): bool => $job->delay === null && $job->translationKeyIds === [$bye->id]);
    expect($hold->fresh()->status)->toBe(CreditHoldStatus::Released)
        ->and($immediateJobs)->toHaveCount(1);
});

test('settling a standard request resumes deferred jobs only once no other holds remain', function (): void {
    Queue::fake();
    config()->set('billing.credits.starter_grant_usd_micros', 500_000);
    $team = hostedTeamWithCredit();
    $project = batchTestProject($team);
    $first = batchTestKey($project, 'Hello');
    $second = batchTestKey($project, 'World');
    $waiting = batchTestKey($project, 'Goodbye');

    // A large hold leaves room for small standard requests, while we park a deferred job.
    $blockingHold = CreditHold::query()->create([
        'team_id' => $team->id,
        'key' => 'batch-item:999999',
        'provider' => 'openai',
        'amount_usd_micros' => 490_000,
        'max_cost_usd_micros' => 490_000,
        'status' => CreditHoldStatus::Held,
        'expires_at' => now()->addHour(),
    ]);
    handleJob(new BatchTranslateTranslationKeysJob([$waiting->id], language_token('fr'), language_token('en')));
    $deferred = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($deferred->delay)->not->toBeNull();

    // While $blockingHold is still held, settling a standard request must not spam-resume the deferred job.
    $blockingHold->update(['amount_usd_micros' => 300_000, 'max_cost_usd_micros' => 300_000]);
    Prism::fake([standardTranslationResponse('Bonjour')]);
    handleJob(new BatchTranslateTranslationKeysJob([$first->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard));
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);

    // Once the other hold is released, settling the next standard request leaves 0 holds and resumes immediately.
    $blockingHold->update(['status' => CreditHoldStatus::Released]);
    Prism::fake([standardTranslationResponse('Monde')]);
    handleJob(new BatchTranslateTranslationKeysJob([$second->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard));

    $resumed = Queue::pushed(BatchTranslateTranslationKeysJob::class)
        ->reject(fn (BatchTranslateTranslationKeysJob $job): bool => $job === $deferred)
        ->sole();
    expect($resumed->translationKeyIds)->toBe([$waiting->id])
        ->and($resumed->delay)->toBeNull();
});

test('a standard BYOK retry skips a completed key and recovers the next paid output', function (): void {
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $bye = batchTestKey($project, 'Bye');
    $resolver = Mockery::mock(AiCredentialResolver::class);
    $resolver->shouldReceive('forTeam')->andReturn(new AiProviderCredentials('openai', AiCredentialSource::Team, 'sk-team', $project->team_id));
    app()->instance(AiCredentialResolver::class, $resolver);
    app()->instance(AiSpendGate::class, new UnrestrictedAiSpendGate);
    $crash = true;
    TranslationValue::creating(function (TranslationValue $value) use (&$crash): void {
        if ($crash && $value->translation_value === 'Au revoir') {
            $crash = false;
            throw new Error('second write failed');
        }
    });
    $job = new BatchTranslateTranslationKeysJob([$hello->id, $bye->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);
    $provider = Prism::fake([standardTranslationResponse('Bonjour'), standardTranslationResponse('Au revoir')]);
    expect(fn () => handleJob($job))->toThrow(Error::class, 'second write failed');
    $provider->assertCallCount(2);
    expect(latestFrenchValue($hello))->toBe('Bonjour')->and(latestFrenchValue($bye))->toBeNull();

    $retry = Prism::fake([standardTranslationResponse('Duplicate')]);
    handleJob(unserialize(serialize($job)));
    $retry->assertCallCount(0);
    expect(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(latestFrenchValue($bye))->toBe('Au revoir')
        ->and(AiUsageRecord::query()->count())->toBe(2)
        ->and(AiTranslationOutput::query()->whereNotNull('response')->count())->toBe(0);
});

test('a queue retry of a job whose request was already charged sends nothing again and shows no credit notice', function (): void {
    $team = Team::factory()->create();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    $gate = recordingSpendGate();
    Prism::fake([standardTranslationResponse('Bonjour')]);
    $job = new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);
    handleJob($job);

    $retry = unserialize(serialize($job));
    $fake = Prism::fake([]);
    handleJob($retry);

    $fake->assertCallCount(0);
    expect($gate->answers)->toBe([AiSpendReservation::Held])
        ->and(AiUsageRecord::query()->count())->toBe(1)
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([])
        ->and(latestFrenchValue($hello))->toBe('Bonjour')
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
});

test('replaying the parent after its follow-up finished cannot charge a second time', function (): void {
    Queue::fake();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    $job = new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), maxDurationSeconds: 0, processingMode: AiProcessingMode::Standard);
    handleJob($job);
    $followUp = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    $followUp->maxDurationSeconds = 120;
    Prism::fake([standardTranslationResponse('Bonjour')]);
    handleJob($followUp);

    // Without the stored value the target version matches again, so only the settled request stops the replay.
    TranslationValue::query()->where('translation_key_id', $hello->id)->where('language_code', language_token('fr'))->delete();
    $job->maxDurationSeconds = 120;
    $fake = Prism::fake([]);
    handleJob($job);
    $fake->assertCallCount(0);
    expect($gate->answers)->toBe([AiSpendReservation::Held, AiSpendReservation::AlreadySettled])
        ->and($gate->reserved[0]->key)->toBe($gate->reserved[1]->key);
});

test('a request whose hold was released is held again on retry, and charged once', function (): void {
    billWithoutCreditLimits();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    Http::fake(['*' => Http::response(['error' => ['message' => 'bad request']], 400)]);
    $job = new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);
    try {
        handleJob($job);
    } catch (Throwable) {
        // A job whose key failed may be retried by the queue.
    }
    $releasedKeys = $gate->released;

    Prism::fake([standardTranslationResponse('Bonjour')]);
    handleJob(unserialize(serialize($job)));

    expect($releasedKeys)->not->toBe([])
        ->and($gate->settled)->toHaveCount(1)
        ->and(array_keys($gate->settled)[0])->toBe($releasedKeys[0])
        ->and(end($gate->answers))->toBe(AiSpendReservation::Held)
        ->and(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(billedPerKey()[$hello->id])->toBeGreaterThan(0)
        ->and(AiUsageRecord::query()->where('status', 'succeeded')->count())->toBe(1);
});

test('mock requests never touch the spend gate and cost and bill nothing', function (AiProcessingMode $mode): void {
    config()->set('external_services.mode', 'mock');
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();

    runBatchJob([$hello->id], $mode);
    AiTranslationBatch::query()->get()->each(fn (AiTranslationBatch $batch) => app(AiTranslationBatchService::class)->poll($batch));

    $record = AiUsageRecord::query()->sole();
    expect(latestFrenchValue($hello))->toBe('[mock] Hello')
        ->and($gate->reserved)->toBe([])
        ->and($gate->settled)->toBe([])
        ->and($gate->released)->toBe([])
        ->and($record->processing_mode)->toBe($mode)
        ->and($record->list_price_usd_micros)->toBeGreaterThan(0)
        ->and($record->provider_cost_usd_micros)->toBe(0)
        ->and($record->billed_usd_micros)->toBe(0);
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('a batch fallback after midnight belongs to the original job, and each key is charged once', function (): void {
    billWithoutCreditLimits();
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $goodbye = batchTestKey($project, 'Goodbye');
    $gate = recordingSpendGate();
    $server = fakeBatchProvider('openai');

    Carbon::setTestNow('2026-12-21 23:30:00');
    handleJob(new BatchTranslateTranslationKeysJob([$hello->id, $goodbye->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Batch));
    $batch = AiTranslationBatch::query()->sole();

    Carbon::setTestNow('2026-12-22 00:31:00');
    $polls = 0;
    while (app(AiTranslationBatchService::class)->poll($batch->refresh()) !== null) {
        expect(++$polls)->toBeLessThan(5);
        Carbon::setTestNow(now()->addMinute());
    }

    $fallback = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($server->cancels)->toBe(1)
        ->and($fallback->translationKeyIds)->toBe([$goodbye->id]);

    Prism::fake([standardTranslationResponse('Au revoir')]);
    handleJob($fallback);

    $items = AiTranslationBatchItem::query()->orderBy('id')->get();
    expect($gate->reserved)->toHaveCount(3)
        ->and(array_keys($gate->settled))->toHaveCount(2)
        ->and($gate->settled)->toHaveKey("batch-item:{$items[0]->id}")
        ->and($gate->released)->toBe(["batch-item:{$items[1]->id}"])
        ->and(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(latestFrenchValue($goodbye))->toBe('Au revoir')
        ->and(AiUsageRecord::query()->where('billed_usd_micros', '>', 0)->pluck('translation_key_id')->sort()->values()->all())->toBe([$hello->id, $goodbye->id]);
});

test('a batch the provider settles only after the fallback records what it still charged once, unbilled, and stores nothing', function (): void {
    billWithoutCreditLimits();
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $goodbye = batchTestKey($project, 'Goodbye');
    $gate = recordingSpendGate();
    $provider = new class
    {
        public bool $ended = false;

        /** @var list<string> */
        public array $customIds = [];
    };
    Http::fake(function (Request $request) use ($provider) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $request->method() === 'DELETE' => Http::response([]),
            $path === '/v1/files' => (function () use ($provider, $request) {
                foreach (preg_split('/\n/', (string) collect($request->data())->firstWhere('name', 'file')['contents']) as $line) {
                    $provider->customIds[] = json_decode($line, true)['custom_id'];
                }

                return Http::response(['id' => 'file-in']);
            })(),
            $path === '/v1/batches' => Http::response(['id' => 'batch_1', 'status' => 'validating']),
            $path === '/v1/batches/batch_1/cancel' => Http::response(['id' => 'batch_1', 'status' => 'cancelling']),
            $path === '/v1/batches/batch_1' => Http::response($provider->ended
                ? ['id' => 'batch_1', 'status' => 'cancelled', 'input_file_id' => 'file-in', 'output_file_id' => 'file-out']
                : ['id' => 'batch_1', 'status' => 'cancelling', 'input_file_id' => 'file-in']),
            $path === '/v1/files/file-out/content' => Http::response(json_encode(['custom_id' => $provider->customIds[0], 'response' => ['status_code' => 200, 'body' => [
                'id' => 'resp_late',
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"translated_value":"Bonjour (late)"}']]]],
                'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
            ]], 'error' => null])),
            default => Http::response(['error' => 'unexpected '.$path], 404),
        };
    });
    runBatchJob([$hello->id, $goodbye->id]);
    $batch = AiTranslationBatch::query()->sole();
    $service = app(AiTranslationBatchService::class);

    Carbon::setTestNow('2026-12-21 11:01:00');
    expect($service->poll($batch->refresh()))->toBe(60);
    Carbon::setTestNow('2026-12-21 11:17:00');
    expect($service->poll($batch->refresh()))->toBe(900)
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::AwaitingLateResults);

    $fallback = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($fallback->translationKeyIds)->toBe([$hello->id, $goodbye->id])
        ->and(AiUsageRecord::query()->pluck('error_code')->all())->toBe(['batch_not_processed', 'batch_not_processed'])
        ->and($gate->released)->toHaveCount(2);
    Prism::fake([standardTranslationResponse('Bonjour'), standardTranslationResponse('Au revoir')]);
    handleJob($fallback);

    Carbon::setTestNow('2026-12-21 12:00:00');
    expect($service->poll($batch->refresh()))->toBe(900);
    Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');

    $provider->ended = true;
    Carbon::setTestNow('2026-12-21 12:15:00');
    expect($service->poll($batch->refresh()))->toBeNull()
        ->and($service->poll($batch->refresh()))->toBeNull();

    $late = AiUsageRecord::query()->where('error_code', 'late_result')->sole();
    expect($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and($late->translation_key_id)->toBe($hello->id)
        ->and($late->status)->toBe(AiUsageStatus::Succeeded)
        ->and($late->provider_cost_usd_micros)->toBe(intdiv($late->list_price_usd_micros, 2))
        ->and($late->list_price_usd_micros)->toBeGreaterThan(0)
        ->and($late->billed_usd_micros)->toBe(0)
        ->and(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(AiUsageRecord::query()->where('billed_usd_micros', '>', 0)->pluck('translation_key_id')->sort()->values()->all())->toBe([$hello->id, $goodbye->id])
        ->and($gate->settled)->toHaveCount(2);
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE');
});

test('a completed batch with unreadable results falls back once after the deadline and keeps checking for costs', function (): void {
    Queue::fake();
    $key = batchTestKey(batchTestProject(), 'Hello');
    Http::fake([
        '*/v1/files' => Http::response(['id' => 'file-in']),
        '*/v1/batches' => Http::response(['id' => 'batch_1', 'status' => 'validating']),
        '*/v1/batches/batch_1' => Http::response(['id' => 'batch_1', 'status' => 'completed', 'output_file_id' => 'file-out']),
        '*/v1/files/file-out/content' => Http::response([], 404),
    ]);
    runBatchJob([$key->id]);
    $batch = AiTranslationBatch::query()->sole();
    $service = app(AiTranslationBatchService::class);
    expect($service->poll($batch))->toBe(60);
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
    Carbon::setTestNow(now()->addHour());
    expect($service->poll($batch))->toBe(900)
        ->and($service->poll($batch))->toBe(900)
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::AwaitingLateResults);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
});

test('a given-up batch the provider never ends is closed after its processing window without late records', function (): void {
    Queue::fake();
    config()->set('billing.enabled', true);
    $team = Team::factory()->withVerifiedOwner()->create();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    $credit = app(CreditLedger::class)->availableUsdMicros($team);
    $budget = HostedSpend::remainingUsdMicros('openai');
    Http::fake([
        '*/v1/files' => Http::response(['id' => 'file-in']),
        '*/v1/batches' => Http::response(['id' => 'batch_1', 'status' => 'validating']),
        '*/v1/batches/batch_1/cancel' => Http::response(['id' => 'batch_1', 'status' => 'cancelling']),
        '*/v1/batches/batch_1' => Http::response(['id' => 'batch_1', 'status' => 'cancelling', 'input_file_id' => 'file-in']),
        '*' => Http::response([]),
    ]);
    runBatchJob([$hello->id]);
    $batch = AiTranslationBatch::query()->sole();
    $service = app(AiTranslationBatchService::class);
    $heldBudget = HostedSpend::remainingUsdMicros('openai');
    expect($heldBudget)->toBeLessThan($budget);
    DB::table('translation_keys')->where('id', $hello->id)->delete();
    Carbon::setTestNow('2026-12-21 11:01:00');
    $service->poll($batch->refresh());
    Carbon::setTestNow('2026-12-21 11:17:00');
    expect($service->poll($batch->refresh()))->toBe(900)
        ->and(CreditHold::query()->sole()->status)->toBe(CreditHoldStatus::ProviderOnly)
        ->and(app(CreditLedger::class)->availableUsdMicros($team))->toBe($credit)
        ->and(HostedSpend::remainingUsdMicros('openai'))->toBe($heldBudget);
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);

    Carbon::setTestNow('2026-12-22 11:01:00');
    expect($service->poll($batch->refresh()))->toBeNull()
        ->and(HostedSpend::remainingUsdMicros('openai'))->toBe($budget)
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and(AiUsageRecord::query()->pluck('error_code')->all())->toBe(['batch_not_processed']);
});

test('a standard response cut off by the output cap is recorded once, unbilled, and not retried', function (): void {
    Queue::fake();
    Exceptions::fake();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    $truncated = new StructuredResponse(
        steps: new Collection,
        text: '{"translated_value":"Bonj',
        structured: ['translated_value' => 'Bonj'],
        finishReason: FinishReason::Length,
        usage: new Usage(promptTokens: 1000, completionTokens: 16400),
        meta: new Meta('cut-1', 'model'),
    );
    $fake = Prism::fake([$truncated, $truncated]);

    runBatchJob([$hello->id], AiProcessingMode::Standard);

    $fake->assertCallCount(1);
    $record = AiUsageRecord::query()->sole();
    expect(latestFrenchValue($hello))->toBeNull()
        ->and($record->error_code)->toBe('output_truncated')
        ->and($record->billed_usd_micros)->toBe(0)
        ->and($record->provider_cost_usd_micros)->toBe($record->list_price_usd_micros)
        ->and($record->list_price_usd_micros)->toBeGreaterThan(0)
        ->and($gate->settled)->toBe([])
        ->and($gate->released)->toHaveCount(1)
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
    Queue::assertNothingPushed();
    Exceptions::assertReported(fn (AiOutputTruncatedException $exception) => $exception->translationKeyId === $hello->id);

    runBatchJob([$hello->id], AiProcessingMode::Standard);
    runBatchJob([$hello->id], AiProcessingMode::Standard);
    runBatchJob([$hello->id]);

    $fake->assertCallCount(2);
    $fake->assertRequest(fn (array $requests) => expect($requests[0]->prompt())->toContain('Also fill question')
        ->and($requests[1]->prompt())->toContain('Return null in question.')->not->toContain('Also fill question'));
    expect(AiTranslationBatch::query()->count())->toBe(0);
});

test('a batch result cut off by the output cap is recorded unbilled and never sent again as a standard request', function (string $provider, array $truncatedBody): void {
    Queue::fake();
    Exceptions::fake();
    config()->set('ai_translation.provider', $provider);
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    $text = '{"translated_value":"Bonjour"}';
    Http::fake(function (Request $request) use ($provider, $truncatedBody, $text) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $data = $request->data();

        return match ($provider) {
            'openai' => match (true) {
                $request->method() === 'DELETE' => Http::response([]),
                $path === '/v1/files' => Http::response(['id' => 'file-in']),
                $path === '/v1/batches' => Http::response(['id' => 'batch_1', 'status' => 'validating']),
                $path === '/v1/batches/batch_1' => Http::response(['id' => 'batch_1', 'status' => 'completed', 'input_file_id' => 'file-in', 'output_file_id' => 'file-out']),
                $path === '/v1/files/file-out/content' => Http::response(json_encode(['custom_id' => AiTranslationBatchItem::query()->sole()->customId(), 'response' => ['status_code' => 200, 'body' => [
                    'id' => 'resp_1',
                    'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]],
                    'usage' => ['input_tokens' => 1000, 'output_tokens' => 16400],
                    ...$truncatedBody,
                ]], 'error' => null])),
                default => Http::response([], 404),
            },
            'anthropic' => match (true) {
                $request->method() === 'DELETE' => Http::response([]),
                $path === '/v1/messages/batches' => Http::response(['id' => 'msgbatch_1', 'processing_status' => 'in_progress']),
                $path === '/v1/messages/batches/msgbatch_1' => Http::response(['id' => 'msgbatch_1', 'processing_status' => 'ended', 'results_url' => 'https://api.anthropic.com/v1/messages/batches/msgbatch_1/results']),
                $path === '/v1/messages/batches/msgbatch_1/results' => Http::response(json_encode(['custom_id' => AiTranslationBatchItem::query()->sole()->customId(), 'result' => ['type' => 'succeeded', 'message' => [
                    'id' => 'msg_1',
                    'content' => [['type' => 'text', 'text' => $text]],
                    'usage' => ['input_tokens' => 1000, 'output_tokens' => 16400],
                    ...$truncatedBody,
                ]]])),
                default => Http::response([], 404),
            },
            default => match (true) {
                $request->method() === 'DELETE' => Http::response([]),
                str_ends_with($path, ':batchGenerateContent') => Http::response(['name' => 'batches/abc', 'metadata' => ['state' => 'BATCH_STATE_PENDING']]),
                $path === '/v1beta/batches/abc' => Http::response(['name' => 'batches/abc', 'metadata' => ['state' => 'BATCH_STATE_SUCCEEDED'], 'done' => true, 'response' => ['inlinedResponses' => ['inlinedResponses' => [
                    ['metadata' => ['key' => AiTranslationBatchItem::query()->sole()->customId()], 'response' => [
                        'responseId' => 'gem_1',
                        'candidates' => [['content' => ['parts' => [['text' => $text]]], ...$truncatedBody]],
                        'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 16400],
                    ]],
                ]]]]),
                default => Http::response([], 404),
            },
        };
    });

    runBatchJob([$hello->id]);
    expect(app(AiTranslationBatchService::class)->poll(AiTranslationBatch::query()->sole()))->toBeNull();

    $record = AiUsageRecord::query()->sole();
    expect(latestFrenchValue($hello))->toBeNull()
        ->and($record->error_code)->toBe('output_truncated')
        ->and($record->billed_usd_micros)->toBe(0)
        ->and($record->provider_cost_usd_micros)->toBeGreaterThan(0)
        ->and(AiTranslationBatchItem::query()->sole()->status)->toBe(AiTranslationBatchItemStatus::Completed)
        ->and(AiTranslationTruncation::query()->sole()->attempts)->toBe(1)
        ->and($gate->released)->toHaveCount(1)
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
    Exceptions::assertReported(AiOutputTruncatedException::class);
})->with([
    'openai' => ['openai', ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens']]],
    'anthropic' => ['anthropic', ['stop_reason' => 'max_tokens']],
    'gemini' => ['gemini', ['finishReason' => 'MAX_TOKENS']],
]);

test('no request has an output cap, whoever pays for it, while the estimate for its credit hold stays', function (AiKeyProvider $provider, string $capPath, ?int $expected, bool $ownKey): void {
    useAiCredentialKeys();
    config()->set('ai_translation.provider', $provider->value);
    $team = Team::factory()->create();
    if ($ownKey) {
        TeamAiProviderKey::factory()->for($team)->forProvider($provider)->create();
    }
    $gate = recordingSpendGate();
    Queue::fake();
    $server = fakeBatchProvider($provider->value);
    runBatchJob([batchTestKey(batchTestProject($team), 'Hello')->id]);

    expect($server->bodies)->toHaveCount(1)
        ->and(data_get($server->bodies[0], $capPath))->toBe($expected)
        ->and(data_get($server->bodies[0], 'generationConfig.thinkingConfig'))->toBeNull()
        ->and($gate->reserved[0]->credentialSource)->toBe($ownKey ? AiCredentialSource::Team : AiCredentialSource::Platform)
        ->and($gate->reserved[0]->estimatedOutputTokens)->toBe(2048 + strlen('Hello'))
        ->and(app(AiTranslationRequestFactory::class)->estimatedOutputTokens(str_repeat('x', 40000)))->toBe(32768);
})->with([
    'openai' => [AiKeyProvider::OpenAI, 'max_output_tokens', null],
    'anthropic, which requires a value' => [AiKeyProvider::Anthropic, 'max_tokens', 64000],
    'gemini' => [AiKeyProvider::Gemini, 'generationConfig.maxOutputTokens', null],
])->with(['platform key' => false, 'own key' => true]);

test('with the real credit gate, a batch fallback after midnight is charged once per key', function (): void {
    config()->set('billing.enabled', true);
    Queue::fake();
    Carbon::setTestNow('2026-12-21 23:00:00');
    $team = Team::factory()->withVerifiedOwner()->create();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $goodbye = batchTestKey($project, 'Goodbye');
    $server = fakeBatchProvider('openai');
    $ledger = app(CreditLedger::class);
    $credit = $ledger->availableUsdMicros($team);
    expect(app(AiSpendGate::class))->toBeInstanceOf(CreditBalanceSpendGate::class)
        ->and($credit)->toBeGreaterThan(0);

    Carbon::setTestNow('2026-12-21 23:30:00');
    handleJob(new BatchTranslateTranslationKeysJob([$hello->id, $goodbye->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Batch));
    $batch = AiTranslationBatch::query()->sole();
    expect($ledger->availableUsdMicros($team))->toBeLessThan($credit);

    Carbon::setTestNow('2026-12-22 00:31:00');
    $polls = 0;
    while (! in_array(app(AiTranslationBatchService::class)->poll($batch->refresh()), [null, 900], true)) {
        expect(++$polls)->toBeLessThan(5);
        Carbon::setTestNow(now()->addMinute());
    }
    $fallback = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    Prism::fake([standardTranslationResponse('Au revoir')]);
    handleJob($fallback);

    // Simulate losing the worker after queue delivery but before clearing the pending flag.
    Queue::fake();
    $batch->refresh()->update(['fallback_pending' => true]);
    $stale = clone $batch;
    Carbon::setTestNow(now()->addMinutes(10));
    (new ResumeStalledAiTranslationBatchesJob)->handle();
    Queue::pushed(PollAiTranslationBatchJob::class)->sole()->handle(app(AiTranslationBatchService::class));
    expect(app(AiTranslationBatchService::class)->poll($stale))->toBeNull()
        ->and($batch->refresh()->fallback_pending)->toBeFalse();
    $retry = Prism::fake([]);
    handleJob(Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole());
    $retry->assertCallCount(0);

    $holds = CreditHold::query()->orderBy('id')->get();
    $billable = AiUsageRecord::query()->where('billed_usd_micros', '>', 0)->get();
    $expectedCharge = (int) $billable->sum('billed_usd_micros');
    expect($server->cancels)->toBe(1)
        ->and($billable->pluck('translation_key_id')->sort()->values()->all())->toBe([$hello->id, $goodbye->id])
        ->and($holds->pluck('status')->all())->toBe([CreditHoldStatus::Settled, CreditHoldStatus::Released, CreditHoldStatus::Settled])
        ->and((int) $holds->sum('charged_usd_micros'))->toBe($expectedCharge)
        ->and($ledger->availableUsdMicros($team))->toBe($credit - $expectedCharge)
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([]);
});

test('a team the gate stops before the job starts is told its credit is used up until it may spend again', function (): void {
    Queue::fake();
    $team = Team::factory()->create();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    $gate = recordingSpendGate(brokeTeamIds: [$team->id]);
    $gate->reserve(new AiSpendRequest($team->id, 'standard:earlier', AiCredentialSource::Platform, 'openai', 'gpt-6.1-terra', 1, 1, now()->addHour()));

    runBatchJob([$hello->id], AiProcessingMode::Standard);
    expect(app(AiSpendReservations::class)->pausedReason($team->id))->toBe('insufficient_credit');

    recordingSpendGate();
    Prism::fake([standardTranslationResponse('Bonjour')]);
    runBatchJob([$hello->id], AiProcessingMode::Standard);
    expect(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([])
        ->and(latestFrenchValue($hello))->toBe('Bonjour');
});

test('the input bound covers multi-byte text, and a provider counting more is reported while the request is still charged in full', function (): void {
    billWithoutCreditLimits();
    Exceptions::fake();
    $requests = app(AiTranslationRequestFactory::class);
    $japanese = str_repeat('翻訳してください', 100);
    expect($requests->maxInputTokens($japanese))->toBeGreaterThanOrEqual(mb_strlen($japanese) + 1024)
        ->and($requests->maxInputTokens($japanese))->toBeGreaterThan(strlen($japanese));

    $hello = batchTestKey(batchTestProject(), 'Hello');
    $tooMany = new StructuredResponse(
        steps: new Collection,
        text: '',
        structured: ['translated_value' => 'Bonjour'],
        finishReason: FinishReason::Stop,
        usage: new Usage(promptTokens: 1_000_000, completionTokens: 10),
        meta: new Meta('big-1', 'model'),
    );
    Prism::fake([$tooMany]);
    runBatchJob([$hello->id], AiProcessingMode::Standard);

    $record = AiUsageRecord::query()->sole();
    expect($record->input_tokens)->toBe(1_000_000)
        ->and($record->billed_usd_micros)->toBe((int) round($record->list_price_usd_micros * 115 / 100));
    Exceptions::assertReported(AiInputBoundExceededException::class);
});

test('during the hosted pause running batches still settle, while their fallback and retries send nothing, hold nothing and show the pause', function (): void {
    config()->set('billing.enabled', true);
    Queue::fake();
    $team = Team::factory()->withVerifiedOwner()->create();
    $project = batchTestProject($team);
    $hello = batchTestKey($project, 'Hello');
    $goodbye = batchTestKey($project, 'Goodbye');
    $thanks = batchTestKey($project, 'Thanks');
    $server = fakeBatchProvider('openai');
    runBatchJob([$hello->id, $goodbye->id]);
    $batch = AiTranslationBatch::query()->sole();

    $retry = new BatchTranslateTranslationKeysJob([$thanks->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);
    $retryKey = 'standard:'.(fn () => $this->spendKeyPrefix)->call($retry).":{$thanks->id}";
    expect(app(AiSpendGate::class)->reserve(new AiSpendRequest($team->id, $retryKey, AiCredentialSource::Platform, 'openai', 'gpt-6.1-terra', 100, 100, now()->addHour())))->toBe(AiSpendReservation::Held);

    $this->artisan('billing:hosted-spend', ['action' => 'pause'])->assertSuccessful();

    Carbon::setTestNow('2026-12-21 11:01:00');
    $polls = 0;
    while (! in_array(app(AiTranslationBatchService::class)->poll($batch->refresh()), [null, 900], true)) {
        expect(++$polls)->toBeLessThan(5);
        Carbon::setTestNow(now()->addMinute());
    }
    $fallback = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    $prism = Prism::fake([]);
    handleJob($fallback);
    handleJob($retry);

    $prism->assertCallCount(0);
    expect($server->cancels)->toBe(1)
        ->and(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(CreditHold::query()->where('key', 'like', 'batch-item:%')->orderBy('id')->pluck('status')->all())->toBe([CreditHoldStatus::Settled, CreditHoldStatus::Released])
        ->and(CreditHold::query()->held()->count())->toBe(0)
        ->and(CreditHold::query()->where('key', $retryKey)->value('status'))->toBe(CreditHoldStatus::Released)
        ->and(app(AiSpendReservations::class)->pausedReason($team->id))->toBe('spend_paused')
        ->and($this->locks->calls)->toContain("release:{$goodbye->id}", "release:{$thanks->id}");
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);

    $this->artisan('billing:hosted-spend', ['action' => 'resume'])->assertSuccessful();
    Prism::fake([standardTranslationResponse('Merci')]);
    handleJob(new BatchTranslateTranslationKeysJob([$thanks->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard));
    expect(latestFrenchValue($thanks))->toBe('Merci')
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([]);
});

test('a refusal under the hosted pause releases the refused key and defers nothing', function (AiProcessingMode $mode): void {
    Queue::fake();
    $team = Team::factory()->create();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    $gate = recordingSpendGate(heldUpTeamIds: [$team->id]);
    app()->instance(AiSpendStatus::class, new class implements AiSpendStatus
    {
        public function isPaused(): bool
        {
            return true;
        }

        public function paymentFailed(Team $team): bool
        {
            return false;
        }
    });
    fakeBatchProvider('openai');
    $fake = Prism::fake([]);

    runBatchJob([$hello->id], $mode);

    $fake->assertCallCount(0);
    expect($gate->reserved)->toHaveCount(1)
        ->and($gate->released)->toBe([$gate->reserved[0]->key])
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
    Queue::assertNothingPushed();
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

/**
 * A hosted team with starter credit.
 */
function hostedTeamWithCredit(): Team
{
    config()->set('billing.enabled', true);

    return Team::factory()->withVerifiedOwner()->create();
}

test('a crash between recording a standard request and settling its hold rolls both back, so the retry is charged once', function (): void {
    $team = hostedTeamWithCredit();
    $context = new AiUsageContext($team->id, languageCode: 'fr', spendKey: 'standard:crash-before');
    $client = app(AiTranslationClient::class);
    $crash = true;
    AiUsageRecord::created(function () use (&$crash): void {
        if ($crash) {
            throw new Error('worker killed');
        }
    });

    Carbon::setTestNow('2026-12-21 23:55:00');
    Prism::fake([standardTranslationResponse('Bonjour')]);
    expect(fn () => $client->translate('Hello', $context))->toThrow(Error::class);
    expect(AiUsageRecord::query()->count())->toBe(0)
        ->and(CreditHold::query()->sole()->status)->toBe(CreditHoldStatus::Held);

    $crash = false;
    Carbon::setTestNow('2026-12-22 00:10:00');
    $retry = Prism::fake([standardTranslationResponse('Bonjour')]);
    $client->translate('Hello', $context);

    $retry->assertCallCount(1);
    $record = AiUsageRecord::query()->sole();
    $hold = CreditHold::query()->sole();
    expect($hold->status)->toBe(CreditHoldStatus::Settled)
        ->and($hold->ai_usage_record_id)->toBe($record->id)
        ->and($hold->charged_usd_micros)->toBe($record->billed_usd_micros);
});

test('the client keeps a paid output only where the caller bound it, and a settled request is never sent again', function (): void {
    $team = hostedTeamWithCredit();
    $client = app(AiTranslationClient::class);
    $ledger = app(CreditLedger::class);
    $context = fn (string $key) => new AiUsageContext($team->id, languageCode: 'fr', spendKey: $key);

    Carbon::setTestNow('2026-12-21 23:55:00');
    $client->bindOutput('standard:bound', 41, sha1('ctx'), 3);
    Prism::fake([standardTranslationResponse('Bonjour'), standardTranslationResponse('Salut')]);
    $client->translate('Hello', $context('standard:bound'));
    $client->translate('Hi', $context('standard:unbound'));
    $balance = $ledger->balanceUsdMicros($team);

    expect($client->keptOutput('standard:bound'))
        ->response->toBe('{"translated_value":"Bonjour"}')
        ->source_value_id->toBe(41)
        ->source_context_hash->toBe(sha1('ctx'))
        ->target_version->toBe(3)
        ->and($client->keptOutput('standard:unbound'))->toBeNull()
        ->and(AiTranslationOutput::query()->count())->toBe(1);

    Carbon::setTestNow('2026-12-22 00:10:00');
    $retry = Prism::fake([]);
    expect(fn () => $client->translate('Hello', $context('standard:bound')))->toThrow(AiSpendAlreadySettledException::class);

    $retry->assertCallCount(0);
    expect(AiUsageRecord::query()->count())->toBe(2)
        ->and($ledger->balanceUsdMicros($team))->toBe($balance);
});

test('a team whose plan payment failed is told so, not that its credit is used up', function (AiProcessingMode $mode): void {
    Queue::fake();
    $team = hostedTeamWithCredit();
    $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_failed', 'stripe_status' => 'past_due']);
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    $fake = Prism::fake([]);
    fakeBatchProvider('openai');

    runBatchJob([$hello->id], $mode);

    $fake->assertCallCount(0);
    expect(app(CreditLedger::class)->availableUsdMicros($team))->toBeGreaterThan(0)
        ->and(app(AiSpendReservations::class)->pausedReason($team->id))->toBe('payment_failed')
        ->and(AiTranslationBatch::query()->count())->toBe(0)
        ->and(CreditHold::query()->count())->toBe(0);
})->with([AiProcessingMode::Batch, AiProcessingMode::Standard]);

test('a replay after the second attempt succeeded but before the write sends nothing, writes the kept output and charges once', function (): void {
    $team = hostedTeamWithCredit();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    $malformed = new StructuredResponse(
        steps: new Collection,
        text: 'not json',
        structured: [],
        finishReason: FinishReason::Stop,
        usage: new Usage(promptTokens: 1000, completionTokens: 10),
        meta: new Meta('bad-0', 'model'),
    );
    $crash = true;
    TranslationValue::creating(function (TranslationValue $value) use (&$crash): void {
        if ($crash && $value->translation_value === 'Bonjour') {
            throw new Error('worker killed before the write');
        }
    });
    $job = new BatchTranslateTranslationKeysJob([$hello->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    Carbon::setTestNow('2026-12-21 23:55:00');
    $first = Prism::fake([$malformed, standardTranslationResponse('Bonjour')]);
    expect(fn () => handleJob($job))->toThrow(Error::class, 'worker killed before the write');
    $first->assertCallCount(2);
    expect(latestFrenchValue($hello))->toBeNull()
        ->and(AiTranslationOutput::query()->count())->toBe(1);

    $retry = Prism::fake([]);
    expect(fn () => handleJob(unserialize(serialize($job))))->toThrow(Error::class, 'worker killed before the write');
    $retry->assertCallCount(0);
    expect(AiTranslationOutput::query()->whereNotNull('response')->count())->toBe(1);

    $crash = false;
    Carbon::setTestNow('2026-12-22 00:10:00');
    $replay = Prism::fake([]);
    handleJob(unserialize(serialize($job)));

    $replay->assertCallCount(0);
    $billed = AiUsageRecord::query()->where('billed_usd_micros', '>', 0)->get();
    $hold = CreditHold::query()->sole();
    expect(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(AiTranslationOutput::query()->count())->toBe(0)
        ->and(AiUsageRecord::query()->count())->toBe(2)
        ->and($billed)->toHaveCount(1)
        ->and($hold->status)->toBe(CreditHoldStatus::Settled)
        ->and($hold->ai_usage_record_id)->toBe($billed->sole()->id)
        ->and($hold->charged_usd_micros)->toBe($billed->sole()->billed_usd_micros);

    $again = Prism::fake([]);
    handleJob(unserialize(serialize($job)));
    $again->assertCallCount(0);
    expect(AiUsageRecord::query()->count())->toBe(2)
        ->and(CreditHold::query()->sole()->status)->toBe(CreditHoldStatus::Settled);
});

/**
 * A provider whose create request gets no clear answer: $createStatus, or a lost
 * connection when it is 0. Its batch list shows the batch only once $server->created
 * is set; Anthropic's shows it ended only once $server->ended is set, and always
 * lists a decoy batch of the same size with other custom IDs.
 *
 * @return object{creates: int, customIds: list<string>, token: string|null, created: bool, ended: bool, listStatus: int, foundId: string}
 */
function unconfirmedBatchProvider(string $provider, int $createStatus): object
{
    config()->set('ai_translation.provider', $provider);
    $server = new class
    {
        public int $creates = 0;

        /** @var list<string> */
        public array $customIds = [];

        public ?string $token = null;

        public bool $created = false;

        public bool $ended = true;

        public int $listStatus = 200;

        public string $foundId = '';
    };
    $server->foundId = ['openai' => 'batch_found', 'anthropic' => 'msgbatch_found', 'gemini' => 'batches/found'][$provider];
    $createAnswer = fn () => $createStatus === 0 ? Http::failedConnection() : Http::response(['error' => 'try again'], $createStatus);

    Http::fake(function (Request $request) use ($server, $provider, $createAnswer) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $isList = $request->method() === 'GET' && in_array($path, ['/v1/batches', '/v1/messages/batches', '/v1beta/batches'], true);

        if ($isList && $server->listStatus !== 200) {
            return Http::response(['error' => 'unavailable'], $server->listStatus);
        }

        return match (true) {
            $path === '/v1/files' => (function () use ($server, $request) {
                foreach (preg_split('/\n/', (string) collect($request->data())->firstWhere('name', 'file')['contents']) as $line) {
                    $server->customIds[] = json_decode($line, true)['custom_id'];
                }

                return Http::response(['id' => 'file-in']);
            })(),
            $request->method() === 'POST' && $path === '/v1/batches' => (function () use ($server, $request, $createAnswer) {
                $server->creates++;
                $server->token = $request->data()['metadata']['curlydots_submission'];

                return $createAnswer();
            })(),
            $request->method() === 'POST' && $path === '/v1/messages/batches' => (function () use ($server, $request, $createAnswer) {
                $server->creates++;
                $server->customIds = array_column($request->data()['requests'], 'custom_id');

                return $createAnswer();
            })(),
            $request->method() === 'POST' && str_ends_with($path, ':batchGenerateContent') => (function () use ($server, $request, $createAnswer) {
                $server->creates++;
                $server->token = $request->data()['batch']['display_name'];
                $server->customIds = array_map(fn (array $inline) => $inline['metadata']['key'], $request->data()['batch']['input_config']['requests']['requests']);

                return $createAnswer();
            })(),
            $isList && $provider === 'openai' => Http::response(['data' => [
                ...($server->created ? [['id' => 'batch_found', 'created_at' => now()->subMinutes(9)->getTimestamp(), 'metadata' => ['curlydots_submission' => $server->token]]] : []),
                ['id' => 'batch_older', 'created_at' => now()->subDays(2)->getTimestamp(), 'metadata' => null],
            ], 'has_more' => true, 'last_id' => 'batch_older']),
            $isList && $provider === 'anthropic' => Http::response(['data' => [
                ...($server->created ? [['id' => 'msgbatch_found', 'created_at' => now()->subMinutes(9)->toIso8601String(), 'processing_status' => $server->ended ? 'ended' : 'in_progress', 'archived_at' => null, 'request_counts' => ['processing' => $server->ended ? 0 : count($server->customIds), 'succeeded' => $server->ended ? count($server->customIds) : 0]]] : []),
                ['id' => 'msgbatch_decoy', 'created_at' => now()->subMinutes(8)->toIso8601String(), 'processing_status' => 'ended', 'archived_at' => null, 'request_counts' => ['succeeded' => count($server->customIds)]],
            ], 'has_more' => false]),
            $isList => Http::response(['operations' => [
                ['name' => 'batches/other', 'metadata' => ['displayName' => 'curlydots-translations-other']],
                ...($server->created ? [['name' => 'batches/found', 'metadata' => ['displayName' => $server->token]]] : []),
            ]]),
            in_array($path, ['/v1/messages/batches/msgbatch_found', '/v1/messages/batches/msgbatch_decoy'], true) => Http::response(['processing_status' => 'ended', 'results_url' => 'https://api.anthropic.com'.$path.'/results']),
            $path === '/v1/messages/batches/msgbatch_found/results' => Http::response(implode("\n", array_map(fn (string $customId) => json_encode(['custom_id' => $customId, 'result' => ['type' => 'canceled']]), $server->customIds))),
            $path === '/v1/messages/batches/msgbatch_decoy/results' => Http::response(implode("\n", array_map(fn (int $index) => json_encode(['custom_id' => 'item-other-'.$index, 'result' => ['type' => 'canceled']]), array_keys($server->customIds)))),
            default => Http::response(['error' => 'unexpected '.$request->method().' '.$path], 404),
        };
    });

    return $server;
}

test('a batch create request without a clear answer is sent once, and its keys and holds stay until the batch is looked up', function (string $provider, int $createStatus): void {
    Queue::fake();
    Exceptions::fake();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    $server = unconfirmedBatchProvider($provider, $createStatus);

    runBatchJob([$hello->id]);

    $batch = AiTranslationBatch::query()->sole();
    $item = AiTranslationBatchItem::query()->sole();
    expect($server->creates)->toBe(1)
        ->and($batch->status)->toBe(AiTranslationBatchStatus::Unconfirmed)
        ->and($batch->provider_batch_id)->toBeNull()
        ->and($batch->submission_started_at?->equalTo(now()))->toBeTrue()
        ->and($item->status)->toBe(AiTranslationBatchItemStatus::Pending)
        ->and(AiUsageRecord::query()->count())->toBe(0)
        ->and($gate->released)->toBe([])
        ->and(app(AiSpendReservations::class)->isInFlight($item->spendKey()))->toBeTrue();
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
    Queue::assertPushed(PollAiTranslationBatchJob::class, fn (PollAiTranslationBatchJob $poll) => $poll->batchId === $batch->id);
    Exceptions::assertReported(AiBatchSubmissionUncertainException::class);

    // Long after the in-flight window of a submitted batch, the key is still not sent again.
    Carbon::setTestNow(now()->addHours(2));
    runBatchJob([$hello->id]);
    expect(AiTranslationBatch::query()->count())->toBe(1)
        ->and($server->creates)->toBe(1);
})->with([
    'openai, server error' => ['openai', 503],
    'anthropic, lost connection' => ['anthropic', 0],
    'gemini, request timeout' => ['gemini', 408],
]);

test('an unconfirmed batch the provider did create is found by its token or custom IDs and polled, never sent again', function (string $provider): void {
    Queue::fake();
    Exceptions::fake();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    $server = unconfirmedBatchProvider($provider, 502);
    runBatchJob([$hello->id]);
    $batch = AiTranslationBatch::query()->sole();
    $submittedAt = now()->toImmutable();
    $service = app(AiTranslationBatchService::class);

    // Too early for the provider's list to be trusted: nothing is asked yet.
    Carbon::setTestNow(now()->addMinute());
    expect($service->poll($batch->refresh()))->toBe(300);
    Http::assertNotSent(fn (Request $request) => $request->method() === 'GET');

    $server->created = true;
    Carbon::setTestNow(now()->addMinutes(9));
    expect($service->poll($batch->refresh()))->toBe(60)
        ->and($batch->refresh()->only(['status', 'provider_batch_id']))->toBe(['status' => AiTranslationBatchStatus::Submitted, 'provider_batch_id' => $server->foundId])
        ->and($batch->submitted_at?->equalTo($submittedAt))->toBeTrue()
        ->and(AiTranslationBatchItem::query()->sole()->status)->toBe(AiTranslationBatchItemStatus::Pending)
        ->and($gate->released)->toBe([])
        ->and($server->creates)->toBe(1);
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
})->with(['openai', 'anthropic', 'gemini']);

test('an unconfirmed batch the provider never created releases its holds and its keys are sent again as a batch', function (string $provider): void {
    Queue::fake();
    Exceptions::fake();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    $server = unconfirmedBatchProvider($provider, 500);
    runBatchJob([$hello->id]);
    $batch = AiTranslationBatch::query()->sole();
    $item = AiTranslationBatchItem::query()->sole();
    editFrenchValue($hello, 0);

    Carbon::setTestNow(now()->addMinutes(10));
    expect(app(AiTranslationBatchService::class)->poll($batch->refresh()))->toBeNull()
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and($item->refresh()->status)->toBe(AiTranslationBatchItemStatus::Requeued)
        ->and($gate->released)->toBe([$item->spendKey()])
        ->and(AiUsageRecord::query()->count())->toBe(0)
        ->and($server->creates)->toBe(1);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->translationKeyIds === [$hello->id]
        && $job->processingMode === AiProcessingMode::Batch);

    handleJob(Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole());
    expect($server->creates)->toBe(1)
        ->and(latestFrenchValue($hello))->toBe('Salut (edited)');
})->with(['openai', 'anthropic', 'gemini']);

test('an unconfirmed batch that cannot be looked up keeps its holds until the provider window ends, then falls back unbilled and tells operators', function (string $provider): void {
    Queue::fake();
    Exceptions::fake();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    $server = unconfirmedBatchProvider($provider, 503);
    // OpenAI's list keeps failing; Anthropic shows a candidate that has not ended.
    $provider === 'openai' ? $server->listStatus = 500 : [$server->created, $server->ended] = [true, false];
    runBatchJob([$hello->id]);
    $batch = AiTranslationBatch::query()->sole();
    $item = AiTranslationBatchItem::query()->sole();
    $service = app(AiTranslationBatchService::class);

    Carbon::setTestNow(now()->addMinutes(10));
    expect($service->poll($batch->refresh()))->toBe(900)
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Unconfirmed)
        ->and($gate->released)->toBe([]);
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);

    Carbon::setTestNow(now()->addHours(25));
    expect($service->poll($batch->refresh()))->toBeNull()
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and($batch->fallback_pending)->toBeFalse()
        ->and($service->poll($batch))->toBeNull()
        ->and($item->refresh()->status)->toBe(AiTranslationBatchItemStatus::Fallback)
        ->and(AiUsageRecord::query()->sole()->only(['status', 'error_code', 'billed_usd_micros']))->toBe(['status' => AiUsageStatus::Failed, 'error_code' => 'submission_unconfirmed', 'billed_usd_micros' => 0])
        ->and($gate->released)->toBe([$item->spendKey()])
        ->and($server->creates)->toBe(1);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->translationKeyIds === [$hello->id]
        && $job->processingMode === AiProcessingMode::Standard);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
    Exceptions::assertReported(fn (AiBatchSubmissionUncertainException $exception) => str_contains($exception->getMessage(), "batch {$batch->id} could not be confirmed"));
})->with(['openai', 'anthropic']);

test('a batch left behind by a worker that died is resumed: an unconfirmed one is found, one never sent releases its holds', function (): void {
    Queue::fake();
    Exceptions::fake();
    $gate = recordingSpendGate();
    $server = unconfirmedBatchProvider('openai', 503);
    $server->created = true;
    $server->token = 'b8d7d6f4-6a7e-4a55-9d0e-5c7d1f6e2a10';
    $team = Team::factory()->create();
    $project = batchTestProject($team);
    $batchFor = fn (array $attributes) => tap(AiTranslationBatch::factory()->create([
        'provider_batch_id' => null, 'submitted_at' => null, 'target_language' => language_token('fr'), 'source_language' => language_token('en'), ...$attributes,
    ]), fn (AiTranslationBatch $batch) => AiTranslationBatchItem::factory()->create([
        'ai_translation_batch_id' => $batch->id, 'team_id' => $team->id, 'project_id' => $project->id, 'translation_key_id' => batchTestKey($project, 'Hello')->id,
    ]));
    Carbon::setTestNow('2026-12-21 09:40:00');
    $crashedWhileSending = $batchFor(['status' => AiTranslationBatchStatus::Unconfirmed, 'submission_token' => $server->token, 'submission_started_at' => now()]);
    $neverSent = $batchFor(['status' => AiTranslationBatchStatus::Submitted]);
    Carbon::setTestNow('2026-12-21 09:54:00');
    $stillBeingBuilt = $batchFor(['status' => AiTranslationBatchStatus::Submitted]);
    Carbon::setTestNow('2026-12-21 10:00:00');

    (new ResumeStalledAiTranslationBatchesJob)->handle();
    Queue::assertPushed(PollAiTranslationBatchJob::class, fn (PollAiTranslationBatchJob $poll) => $poll->batchId === $crashedWhileSending->id);
    Queue::assertPushed(PollAiTranslationBatchJob::class, fn (PollAiTranslationBatchJob $poll) => $poll->batchId === $neverSent->id);

    $service = app(AiTranslationBatchService::class);
    expect($service->poll($crashedWhileSending))->toBe(60)
        ->and($crashedWhileSending->refresh()->provider_batch_id)->toBe('batch_found')
        ->and($service->poll($neverSent))->toBeNull()
        ->and($neverSent->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and($neverSent->items()->sole()->status)->toBe(AiTranslationBatchItemStatus::Requeued)
        ->and($service->poll($stillBeingBuilt))->toBe(60)
        ->and($stillBeingBuilt->refresh()->status)->toBe(AiTranslationBatchStatus::Submitted)
        ->and($gate->released)->toBe([$neverSent->items()->sole()->spendKey()])
        ->and($server->creates)->toBe(0);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->translationKeyIds === [$neverSent->items()->sole()->translation_key_id]
        && $job->processingMode === AiProcessingMode::Batch);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
});

test('a team that adds its own key after the job checked it is taken out of the platform batch before anything is reserved', function (): void {
    Queue::fake();
    $hostedTeam = Team::factory()->create();
    $switchingTeam = Team::factory()->create();
    $hosted = batchTestKey(batchTestProject($hostedTeam), 'Hello');
    $switching = batchTestKey(batchTestProject($switchingTeam), 'Goodbye');
    app()->instance(AiCredentialResolver::class, new class($switchingTeam->id) implements AiCredentialResolver
    {
        private int $switchingLookups = 0;

        public function __construct(private int $switchingTeamId) {}

        public function forTeam(int $teamId): AiProviderCredentials
        {
            // The job's check still sees the platform key; the team adds its own right after.
            return $teamId === $this->switchingTeamId && $this->switchingLookups++ > 0
                ? new AiProviderCredentials('openai', AiCredentialSource::Team, 'sk-team-key', $teamId, version: 'v1')
                : new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
        }

        public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials
        {
            return new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');
        }

        public function reportRejected(AiProviderCredentials $credentials): void {}
    });
    $gate = recordingSpendGate();
    $server = fakeBatchProvider('openai');

    runBatchJob([$hosted->id, $switching->id]);

    expect(collect($gate->reserved)->pluck('teamId')->all())->toBe([$hostedTeam->id])
        ->and(AiTranslationBatchItem::query()->sole()->translation_key_id)->toBe($hosted->id)
        ->and($server->customIds)->toHaveCount(1);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->translationKeyIds === [$switching->id]
        && $job->processingMode === AiProcessingMode::Batch);
});

/**
 * Runs a standard job whose worker dies while writing the paid translation, then
 * returns the job so a test can replay it after changing something.
 */
function crashBeforeStandardWrite(TranslationKey $key): BatchTranslateTranslationKeysJob
{
    $crash = true;
    TranslationValue::creating(function (TranslationValue $value) use (&$crash): void {
        if ($crash && $value->translation_value === 'Bonjour') {
            $crash = false;

            throw new Error('worker killed before the write');
        }
    });
    $job = new BatchTranslateTranslationKeysJob([$key->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);
    Prism::fake([standardTranslationResponse('Bonjour')]);
    try {
        handleJob($job);
    } catch (Throwable) {
        // The queue retries the job.
    }
    expect(AiTranslationOutput::query()->whereNotNull('response')->count())->toBe(1)
        ->and(latestFrenchValue($key))->toBeNull();

    return unserialize(serialize($job));
}

test('a person editing the target after the paid translation but before its write keeps their edit, and nothing is sent again', function (bool $contextChanged): void {
    $team = hostedTeamWithCredit();
    Queue::fake();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    Carbon::setTestNow('2026-12-21 23:55:00');
    $replay = crashBeforeStandardWrite($hello);

    TranslationValue::factory()->create(['translation_key_id' => $hello->id, 'language_code' => language_token('fr'), 'translation_value' => 'Bonjour (humain)', 'version' => 1]);
    if ($contextChanged) {
        $hello->update(['context' => 'Updated alongside the human edit']);
    }
    Carbon::setTestNow('2026-12-22 00:10:00');
    $fake = Prism::fake([]);
    handleJob($replay);

    $fake->assertCallCount(0);
    expect(latestFrenchValue($hello))->toBe('Bonjour (humain)')
        ->and(AiTranslationOutput::query()->count())->toBe(0)
        ->and(AiUsageRecord::query()->where('billed_usd_micros', '>', 0)->count())->toBe(1)
        ->and(CreditHold::query()->sole()->status)->toBe(CreditHoldStatus::Settled)
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
    Queue::assertNothingPushed();
})->with([false, true]);

test('a paid translation is recovered and queued again only for changed source text', function (string $change): void {
    Queue::fake();
    $team = hostedTeamWithCredit();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    Carbon::setTestNow('2026-12-21 23:55:00');
    $replay = crashBeforeStandardWrite($hello);

    if ($change === 'source') {
        TranslationValue::factory()->create(['translation_key_id' => $hello->id, 'language_code' => language_token('en'), 'translation_value' => 'Hello there', 'version' => 1]);
    } else {
        $hello->update(['context' => 'Shown on the checkout button']);
    }
    $this->locks->calls = [];
    $fake = Prism::fake([]);
    handleJob($replay);

    $fake->assertCallCount(0);
    expect(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(AiTranslationOutput::query()->count())->toBe(0)
        ->and(AiUsageRecord::query()->where('billed_usd_micros', '>', 0)->count())->toBe(1);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, (int) ($change === 'source'));
})->with(['source', 'context']);

test('a paid translation is recovered even when the team may not spend any more, without a notice or a hold', function (string $reason): void {
    Queue::fake();
    $team = hostedTeamWithCredit();
    $hello = batchTestKey(batchTestProject($team), 'Hello');
    Carbon::setTestNow('2026-12-21 23:55:00');
    $replay = crashBeforeStandardWrite($hello);

    if ($reason === 'no credit') {
        app()->instance(AiSpendGate::class, new class extends UnrestrictedAiSpendGate
        {
            public function canSpend(Team $team): bool
            {
                return false;
            }

            public function reserve(AiSpendRequest $request): AiSpendReservation
            {
                return AiSpendReservation::Refused;
            }
        });
    } else {
        $this->artisan('billing:hosted-spend', ['action' => 'pause'])->assertSuccessful();
    }
    $fake = Prism::fake([]);
    handleJob($replay);

    $fake->assertCallCount(0);
    expect(latestFrenchValue($hello))->toBe('Bonjour')
        ->and(AiTranslationOutput::query()->count())->toBe(0)
        ->and(app(AiTranslationBlockNotice::class)->reasons([$team->id]))->toBe([])
        ->and(CreditHold::query()->sole()->status)->toBe(CreditHoldStatus::Settled)
        ->and($this->locks->calls)->toContain("release:{$hello->id}");
})->with(['no credit', 'hosted pause']);

test('batch custom IDs are keyed by the batch random token, so another installation on the same account never sends them', function (): void {
    Queue::fake();
    $project = batchTestProject();
    $hello = batchTestKey($project, 'Hello');
    $goodbye = batchTestKey($project, 'Goodbye');
    $server = fakeBatchProvider('anthropic');
    config()->set('ai_translation.provider', 'anthropic');

    runBatchJob([$hello->id, $goodbye->id]);

    $batch = AiTranslationBatch::query()->sole();
    $items = $batch->items()->orderBy('id')->get();
    expect($server->customIds)->toBe($items->map(fn (AiTranslationBatchItem $item) => $item->customId())->all())
        ->and($batch->submission_token)->toMatch('/^[0-9a-f-]{36}$/');
    foreach ($items as $index => $item) {
        expect($server->customIds[$index])->toMatch('/^item-'.$item->id.'-[0-9a-f]{32}$/')
            ->and(strlen($server->customIds[$index]))->toBeLessThanOrEqual(64);
    }

    // The same item ID under another submission token gets an unrelated custom ID.
    $other = AiTranslationBatchItem::query()->find($items[0]->id);
    $other->setRelation('batch', tap(clone $batch)->forceFill(['submission_token' => (string) Str::uuid()]));
    expect($other->customId())->not->toBe($items[0]->customId())
        ->and($other->customId())->toStartWith('item-'.$items[0]->id.'-');
});

test('an Anthropic lookup proves a batch is not ours only from complete results that share none of our IDs', function (Closure $results, ?string $resultsUrl, string $expected): void {
    $ours = ['item-7-'.str_repeat('a', 32), 'item-8-'.str_repeat('b', 32)];
    Http::fake(function (Request $request) use ($results, $resultsUrl, $ours) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match ($path) {
            '/v1/messages/batches' => Http::response(['data' => [
                ['id' => 'msgbatch_candidate', 'created_at' => now()->subMinute()->toIso8601String(), 'processing_status' => 'ended', 'archived_at' => null, 'request_counts' => ['succeeded' => 1, 'canceled' => 1]],
            ], 'has_more' => false]),
            '/v1/messages/batches/msgbatch_candidate' => Http::response(['processing_status' => 'ended', 'results_url' => $resultsUrl]),
            '/v1/messages/batches/msgbatch_candidate/results' => Http::response($results($ours)),
            default => Http::response(['error' => 'unexpected '.$path], 404),
        };
    });
    $lookup = fn () => app(AnthropicBatchGateway::class)->findSubmitted(
        new AiProviderCredentials('anthropic', AiCredentialSource::Platform, 'sk-ant-platform'),
        'unused-token',
        now()->subMinutes(5),
        array_reverse($ours),
    );
    $line = fn (string $customId): string => json_encode(['custom_id' => $customId, 'result' => ['type' => 'canceled']]);

    match ($expected) {
        'ours' => expect($lookup())->toBe('msgbatch_candidate'),
        'absent' => expect($lookup())->toBeNull(),
        'unresolved' => expect($lookup)->toThrow(fn (AiBatchSubmissionUncertainException $exception) => expect($exception->errorCode)->toBe('lookup_pending')),
    };
})->with([
    'complete results with exactly our IDs' => [fn (array $ours) => implode("\n", array_map(fn ($id) => json_encode(['custom_id' => $id, 'result' => ['type' => 'canceled']]), $ours))."\n", 'https://api.anthropic.com/v1/messages/batches/msgbatch_candidate/results', 'ours'],
    'complete results of another installation with sequential IDs' => [fn () => json_encode(['custom_id' => 'item-7', 'result' => ['type' => 'canceled']])."\n".json_encode(['custom_id' => 'item-8', 'result' => ['type' => 'canceled']]), 'https://api.anthropic.com/v1/messages/batches/msgbatch_candidate/results', 'absent'],
    'no results_url yet' => [fn (array $ours) => '', null, 'unresolved'],
    'a cut-off last line' => [fn (array $ours) => json_encode(['custom_id' => 'item-other-1', 'result' => ['type' => 'canceled']])."\n".'{"custom_id":"item-other-2","res', 'https://api.anthropic.com/v1/messages/batches/msgbatch_candidate/results', 'unresolved'],
    'fewer results than requests' => [fn (array $ours) => json_encode(['custom_id' => 'item-other-1', 'result' => ['type' => 'canceled']]), 'https://api.anthropic.com/v1/messages/batches/msgbatch_candidate/results', 'unresolved'],
    'a line without a custom ID next to complete foreign results' => [fn (array $ours) => json_encode(['custom_id' => 'item-other-1'])."\n".json_encode(['result' => ['type' => 'canceled']])."\n".json_encode(['custom_id' => 'item-other-2']), 'https://api.anthropic.com/v1/messages/batches/msgbatch_candidate/results', 'unresolved'],
    'only some of our IDs' => [fn (array $ours) => json_encode(['custom_id' => $ours[0]])."\n".json_encode(['custom_id' => 'item-other-2']), 'https://api.anthropic.com/v1/messages/batches/msgbatch_candidate/results', 'unresolved'],
]);

test('an unconfirmed Anthropic batch whose candidate has unreadable results keeps its holds and is not sent again', function (): void {
    Queue::fake();
    Exceptions::fake();
    $hello = batchTestKey(batchTestProject(), 'Hello');
    $gate = recordingSpendGate();
    config()->set('ai_translation.provider', 'anthropic');
    Http::fake(fn (Request $request) => match ($request->method().' '.parse_url($request->url(), PHP_URL_PATH)) {
        'POST /v1/messages/batches' => Http::response(['error' => 'overloaded'], 503),
        'GET /v1/messages/batches' => Http::response(['data' => [
            ['id' => 'msgbatch_candidate', 'created_at' => now()->toIso8601String(), 'processing_status' => 'ended', 'archived_at' => null, 'request_counts' => ['succeeded' => 1]],
        ], 'has_more' => false]),
        'GET /v1/messages/batches/msgbatch_candidate' => Http::response(['processing_status' => 'ended', 'results_url' => null]),
        default => Http::response([], 404),
    });
    runBatchJob([$hello->id]);
    $batch = AiTranslationBatch::query()->sole();

    Carbon::setTestNow(now()->addMinutes(10));
    expect(app(AiTranslationBatchService::class)->poll($batch->refresh()))->toBe(900)
        ->and($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Unconfirmed)
        ->and(AiTranslationBatchItem::query()->sole()->status)->toBe(AiTranslationBatchItemStatus::Pending)
        ->and($gate->released)->toBe([]);
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
});

test('a failed translation write leaves provider results pending for a single settlement on retry', function () {
    config()->set('ai_translation.provider', 'openai');
    Redis::shouldReceive('command')->andReturn(true);
    Queue::fake();
    $key = batchTestKey(batchTestProject(), 'Hello');
    $server = fakeBatchProvider('openai');
    runBatchJob([$key->id]);
    $batch = AiTranslationBatch::query()->sole();
    $service = app(AiTranslationBatchService::class);
    $server->completed = true;
    $fail = true;
    TranslationValue::creating(function (TranslationValue $value) use (&$fail) {
        if ($fail && $value->is_ai_translation) {
            $fail = false;
            throw new RuntimeException('Transient storage failure');
        }
    });

    expect(fn () => $service->poll($batch))->toThrow(TranslationKeyBatchFailureException::class);
    expect($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Submitted)
        ->and($batch->items()->sole()->status)->toBe(AiTranslationBatchItemStatus::Pending)
        ->and(AiUsageRecord::count())->toBe(0)
        ->and($server->deletes)->toBe([])
        ->and(latestFrenchValue($key))->toBeNull();

    $service->poll($batch->refresh());

    expect($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and(latestFrenchValue($key))->toBe('Bonjour')
        ->and(AiUsageRecord::count())->toBe(1)
        ->and($server->deletes)->not->toBeEmpty()
        ->and(array_count_values($server->sent)['POST /v1/batches'])->toBe(1);
});

test('when a team hits Waiting during batch reservation, remaining items for that team are deferred without extra reserve calls', function () {
    config()->set('ai_translation.provider', 'openai');
    Queue::fake();
    $team = Team::factory()->create();
    $project = batchTestProject($team);
    $keys = [
        batchTestKey($project, 'First'),
        batchTestKey($project, 'Second'),
        batchTestKey($project, 'Third'),
        batchTestKey($project, 'Fourth'),
    ];

    $reserveCalls = 0;
    $gate = new class($reserveCalls) implements AiSpendGate
    {
        public function __construct(public int &$calls) {}

        public function canSpend(Team $team): bool
        {
            return true;
        }

        public function reserve(AiSpendRequest $request): AiSpendReservation
        {
            $this->calls++;

            return $this->calls === 1 ? AiSpendReservation::Held : AiSpendReservation::Waiting;
        }

        public function settle(string $key, AiUsageRecord $record): void {}

        public function release(string $key): void {}
    };
    app()->instance(AiSpendGate::class, $gate);

    $server = fakeBatchProvider('openai');
    runBatchJob(array_map(fn (TranslationKey $k): int => $k->id, $keys));

    // Only 2 reserve() calls: item 1 (Held) and item 2 (Waiting); items 3 and 4 short-circuit.
    expect($reserveCalls)->toBe(2)
        ->and(AiTranslationBatch::query()->sole()->items()->count())->toBe(1);

    $deferred = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($deferred->translationKeyIds)->toBe([$keys[1]->id, $keys[2]->id, $keys[3]->id]);
});
