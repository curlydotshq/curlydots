<?php

use App\Enums\ExternalServiceMode;
use App\Models\Project;
use App\Models\Team;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use App\Modules\Translations\Models\AiTranslationOutput;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationRepair;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\AiBatch\AiBatchGateway;
use App\Modules\Translations\Services\AiBatch\AiBatchGatewayFactory;
use App\Modules\Translations\Services\AiBatch\AiBatchItemResult;
use App\Modules\Translations\Services\AiBatch\AiBatchState;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('ai_translation.database_locks', true);
    config()->set('ai_translation.micro_batch.enabled', true);
    config()->set('ai_translation.micro_batch.max_keys', 10);
    config()->set('ai_translation.micro_batch.max_source_chars', 2000);
    config()->set('ai_translation.micro_batch.max_single_source_chars', 400);
    config()->set('external_services.mode', ExternalServiceMode::Mock->value);
    config()->set('external_services.ai_translation.mock_batch_seconds', 0);
    config()->set('prism.providers.openai.api_key', 'sk-platform');
    config()->set('billing.enabled', false);
    AiTranslationBatchItem::resetMicroBatchingSchemaCache();
});

function microBatchProject(?Team $team = null): Project
{
    $team ??= Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));

    return $project;
}

function billedTeam(): Team
{
    config()->set('billing.enabled', true);
    config()->set('external_services.mode', ExternalServiceMode::Live->value);

    return Team::factory()->withVerifiedOwner()->create();
}

function microBatchKey(Project $project, string $key, string $source): TranslationKey
{
    $model = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => $key,
        'context' => null,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $model->id,
        'language_code' => language_token('en'),
        'translation_value' => $source,
        'version' => 1,
    ]);

    return $model;
}

function latestGerman(TranslationKey $key): ?string
{
    return TranslationValue::query()
        ->where('translation_key_id', $key->id)
        ->where('language_code', language_token('de'))
        ->orderByDesc('version')
        ->value('translation_value');
}

function runMicroBatchJob(array $keyIds, AiProcessingMode $mode): BatchTranslateTranslationKeysJob
{
    $job = new BatchTranslateTranslationKeysJob(
        translationKeyIds: $keyIds,
        targetLanguage: language_token('de'),
        defaultLanguage: language_token('en'),
        processingMode: $mode,
    );
    $job->handle(
        app(AiTranslationService::class),
        app(TranslationValueRepository::class),
        app(TranslationDispatchLockService::class),
    );

    return $job;
}

function batchStructuredFake(array $translations, FinishReason $finishReason = FinishReason::Stop): StructuredResponseFake
{
    return StructuredResponseFake::make()
        ->withStructured(['translations' => $translations])
        ->withText(json_encode(['translations' => $translations], JSON_THROW_ON_ERROR))
        ->withFinishReason($finishReason)
        ->withUsage(new Usage(120, 45))
        ->withMeta(new Meta('req-batch-'.uniqid(), 'gpt-6.1-terra'));
}

function soloStructuredFake(string $value): StructuredResponseFake
{
    return StructuredResponseFake::make()
        ->withStructured(['translated_value' => $value, 'question' => null])
        ->withText(json_encode(['translated_value' => $value, 'question' => null], JSON_THROW_ON_ERROR))
        ->withFinishReason(FinishReason::Stop)
        ->withUsage(new Usage(80, 20))
        ->withMeta(new Meta('req-solo-'.uniqid(), 'gpt-6.1-terra'));
}

test('standard mode micro-batches sibling keys into one request and records one usage row', function (): void {
    Queue::fake();
    $project = microBatchProject();
    $home = microBatchKey($project, 'nav.home', 'Home');
    $pricing = microBatchKey($project, 'nav.pricing', 'Pricing');
    $docs = microBatchKey($project, 'nav.docs', 'Docs');

    runMicroBatchJob([$home->id, $pricing->id, $docs->id], AiProcessingMode::Standard);

    expect(latestGerman($home))->toBe('[mock] Home')
        ->and(latestGerman($pricing))->toBe('[mock] Pricing')
        ->and(latestGerman($docs))->toBe('[mock] Docs')
        ->and(AiUsageRecord::query()->count())->toBe(1);

    $record = AiUsageRecord::query()->sole();
    expect($record->translation_key_id)->toBeNull()
        ->and($record->project_id)->toBe($project->id)
        ->and($record->status)->toBe(AiUsageStatus::Succeeded);
});

test('standard mode keeps long strings solo while micro-batching short siblings', function (): void {
    Queue::fake();
    config()->set('ai_translation.micro_batch.max_single_source_chars', 40);
    $project = microBatchProject();
    $shortA = microBatchKey($project, 'pricing.free', 'Free');
    $shortB = microBatchKey($project, 'pricing.pro', 'Pro');
    $long = microBatchKey($project, 'pricing.terms', str_repeat('Terms ', 12));

    runMicroBatchJob([$shortA->id, $shortB->id, $long->id], AiProcessingMode::Standard);

    expect(latestGerman($shortA))->toBe('[mock] Free')
        ->and(latestGerman($shortB))->toBe('[mock] Pro')
        ->and(latestGerman($long))->toBe('[mock] '.trim(str_repeat('Terms ', 12)))
        ->and(AiUsageRecord::query()->count())->toBe(2);
});

test('standard mode falls back to solo translation for keys omitted by a micro-batch response', function (): void {
    Queue::fake();
    $team = billedTeam();
    $project = microBatchProject($team);
    $a = microBatchKey($project, 'nav.home', 'Home');
    $b = microBatchKey($project, 'nav.pricing', 'Pricing');
    $c = microBatchKey($project, 'nav.docs', 'Docs');

    $fake = Prism::fake([
        batchStructuredFake([
            ['id' => (string) $c->id, 'translated_value' => 'Doku', 'question' => null],
            ['id' => (string) $a->id, 'translated_value' => 'Startseite', 'question' => null],
        ]),
        soloStructuredFake('Preise'),
    ]);

    runMicroBatchJob([$a->id, $b->id, $c->id], AiProcessingMode::Standard);

    expect(latestGerman($a))->toBe('Startseite')
        ->and(latestGerman($b))->toBe('Preise')
        ->and(latestGerman($c))->toBe('Doku')
        ->and(CreditHold::query()->where('status', CreditHoldStatus::Held)->count())->toBe(0);
    $fake->assertCallCount(2);
});

test('standard mode marks responses with only unknown IDs as failed and falls back to solo translation', function (): void {
    Queue::fake();
    $team = billedTeam();
    $project = microBatchProject($team);
    $a = microBatchKey($project, 'nav.home', 'Home');
    $b = microBatchKey($project, 'nav.docs', 'Docs');

    $fake = Prism::fake([
        batchStructuredFake([
            ['id' => '999999', 'translated_value' => 'Halluziniert', 'question' => null],
        ]),
        soloStructuredFake('Startseite'),
        soloStructuredFake('Doku'),
    ]);

    runMicroBatchJob([$a->id, $b->id], AiProcessingMode::Standard);

    expect(latestGerman($a))->toBe('Startseite')
        ->and(latestGerman($b))->toBe('Doku')
        ->and(AiUsageRecord::query()->where('error_code', 'malformed_response')->where('status', AiUsageStatus::Failed)->count())->toBe(1);
    $fake->assertCallCount(3);
});

test('standard mode falls back to solo translation when a micro-batch response is truncated', function (): void {
    Queue::fake();
    $team = billedTeam();
    $project = microBatchProject($team);
    $a = microBatchKey($project, 'nav.home', 'Home');
    $b = microBatchKey($project, 'nav.docs', 'Docs');

    $fake = Prism::fake([
        batchStructuredFake([
            ['id' => (string) $b->id, 'translated_value' => 'Doku', 'question' => null],
        ], FinishReason::Length),
        soloStructuredFake('Startseite'),
        soloStructuredFake('Doku'),
    ]);

    runMicroBatchJob([$a->id, $b->id], AiProcessingMode::Standard);

    expect(latestGerman($a))->toBe('Startseite')
        ->and(latestGerman($b))->toBe('Doku');
    $fake->assertCallCount(3);
});

test('standard mode recovers unwritten siblings after a mid-write crash even when credit is exhausted', function (): void {
    Queue::fake();
    $team = billedTeam();
    $project = microBatchProject($team);
    $a = microBatchKey($project, 'nav.alpha', 'Alpha');
    $b = microBatchKey($project, 'nav.beta', 'Beta');
    $c = microBatchKey($project, 'nav.gamma', 'Gamma');

    $crash = true;
    TranslationValue::creating(function (TranslationValue $value) use (&$crash): void {
        if ($crash && $value->translation_value === 'Beta-DE') {
            $crash = false;

            throw new Error('worker killed after first write');
        }
    });

    $fake = Prism::fake([
        batchStructuredFake([
            ['id' => (string) $a->id, 'translated_value' => 'Alpha-DE', 'question' => null],
            ['id' => (string) $b->id, 'translated_value' => 'Beta-DE', 'question' => null],
            ['id' => (string) $c->id, 'translated_value' => 'Gamma-DE', 'question' => null],
        ]),
    ]);

    $job = new BatchTranslateTranslationKeysJob([$a->id, $b->id, $c->id], language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard);
    try {
        $job->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));
    } catch (Throwable) {
        // Simulated worker crash after writing $a and before writing $b and $c.
    }

    expect(latestGerman($a))->toBe('Alpha-DE')
        ->and(latestGerman($b))->toBeNull()
        ->and(latestGerman($c))->toBeNull()
        ->and(AiTranslationOutput::query()->where('response', '!=', '')->count())->toBe(2);

    // Exhaust credit before replay: paid outputs for $b and $c must still recover at $0 extra cost.
    CreditHold::query()->create([
        'team_id' => $team->id,
        'key' => 'test:uses-all-credit',
        'amount_usd_micros' => app(CreditLedger::class)->availableUsdMicros($team),
        'status' => CreditHoldStatus::Held,
        'expires_at' => now()->addHour(),
    ]);

    $replayed = unserialize(serialize($job));
    $replayed->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));

    expect(latestGerman($a))->toBe('Alpha-DE')
        ->and(latestGerman($b))->toBe('Beta-DE')
        ->and(latestGerman($c))->toBe('Gamma-DE')
        ->and(AiTranslationOutput::query()->where('response', '!=', '')->count())->toBe(0)
        ->and(AiUsageRecord::query()->count())->toBe(1);
    $fake->assertCallCount(1);
});

test('QA repair deferral on one sibling preserves other siblings paid outputs across a crash', function (): void {
    Queue::fake();
    $team = billedTeam();
    $project = microBatchProject($team);
    $defective = microBatchKey($project, 'nav.alpha', 'Count {count}');
    $healthy = microBatchKey($project, 'nav.beta', 'Beta');

    $crash = true;
    TranslationValue::creating(function (TranslationValue $value) use (&$crash): void {
        if ($crash && $value->translation_value === 'Beta-DE') {
            $crash = false;

            throw new Error('worker killed after QA deferral');
        }
    });

    $fake = Prism::fake([
        batchStructuredFake([
            ['id' => (string) $defective->id, 'translated_value' => 'Anzahl ohne Platzhalter', 'question' => null],
            ['id' => (string) $healthy->id, 'translated_value' => 'Beta-DE', 'question' => null],
        ]),
    ]);

    $job = new BatchTranslateTranslationKeysJob([$defective->id, $healthy->id], language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard);
    try {
        $job->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));
    } catch (Throwable) {
        // Worker died right after deferring $defective and before writing $healthy.
    }

    expect(TranslationRepair::query()->where('translation_key_id', $defective->id)->exists())->toBeTrue()
        ->and(latestGerman($healthy))->toBeNull()
        ->and(AiTranslationOutput::query()->where('response', '!=', '')->count())->toBe(1);

    $replayed = unserialize(serialize($job));
    $replayed->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));

    expect(latestGerman($healthy))->toBe('Beta-DE')
        ->and(AiUsageRecord::query()->count())->toBe(1);
    $fake->assertCallCount(1);
});

test('mid-write crash recovery preserves original source_value_id and schedules retranslation when source changed', function (): void {
    Queue::fake();
    $team = billedTeam();
    $project = microBatchProject($team);
    $a = microBatchKey($project, 'nav.alpha', 'Alpha');
    $b = microBatchKey($project, 'nav.beta', 'Beta');
    $originalSourceId = TranslationValue::query()->where('translation_key_id', $b->id)->value('id');

    $crash = true;
    TranslationValue::creating(function (TranslationValue $value) use (&$crash): void {
        if ($crash && $value->translation_value === 'Beta-DE') {
            $crash = false;

            throw new Error('worker killed');
        }
    });

    $fake = Prism::fake([
        batchStructuredFake([
            ['id' => (string) $a->id, 'translated_value' => 'Alpha-DE', 'question' => null],
            ['id' => (string) $b->id, 'translated_value' => 'Beta-DE', 'question' => null],
        ]),
    ]);

    $job = new BatchTranslateTranslationKeysJob([$a->id, $b->id], language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard);
    try {
        $job->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));
    } catch (Throwable) {
        // Crash before writing $b.
    }

    // Source of $b changes before the retry runs.
    TranslationValue::factory()->create([
        'translation_key_id' => $b->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Beta Updated',
        'version' => 2,
    ]);

    $replayed = unserialize(serialize($job));
    $replayed->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));

    $writtenB = TranslationValue::query()
        ->where('translation_key_id', $b->id)
        ->where('language_code', language_token('de'))
        ->sole();
    expect($writtenB->translation_value)->toBe('Beta-DE')
        ->and($writtenB->source_value_id)->toBe($originalSourceId);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $queued): bool => $queued->translationKeyIds === [$b->id]);
    $fake->assertCallCount(1);
});

test('provider batch API mode packs sibling keys into one leader request and stores all items on poll', function (): void {
    Queue::fake();
    $project = microBatchProject();
    $title = microBatchKey($project, 'pricing.title', 'Pricing');
    $sub = microBatchKey($project, 'pricing.subtitle', 'Simple plans');
    $cta = microBatchKey($project, 'pricing.cta', 'Get started');

    runMicroBatchJob([$title->id, $sub->id, $cta->id], AiProcessingMode::Batch);

    $batch = AiTranslationBatch::query()->sole();
    $items = $batch->items()->orderBy('id')->get();
    expect($items)->toHaveCount(3);

    $leaderIds = $items->pluck('request_leader_id')->unique()->values()->all();
    expect($leaderIds)->toHaveCount(1)
        ->and($leaderIds[0])->not->toBeNull();
    $leaders = $items->filter(fn (AiTranslationBatchItem $item): bool => $item->isRequestLeader());
    expect($leaders)->toHaveCount(1);

    app(AiTranslationBatchService::class)->poll($batch);

    expect($batch->refresh()->status)->toBe(AiTranslationBatchStatus::Finished)
        ->and(latestGerman($title))->toBe('[mock] Pricing')
        ->and(latestGerman($sub))->toBe('[mock] Simple plans')
        ->and(latestGerman($cta))->toBe('[mock] Get started')
        ->and(AiUsageRecord::query()->count())->toBe(1);

    $record = AiUsageRecord::query()->sole();
    expect($record->translation_key_id)->toBeNull()
        ->and($batch->items()->pluck('ai_usage_record_id')->unique()->all())->toBe([$record->id]);
});

test('provider batch API mode falls back only omitted keys and disables micro-batching on fallback', function (): void {
    Queue::fake();
    $project = microBatchProject();
    $title = microBatchKey($project, 'pricing.title', 'Pricing');
    $cta = microBatchKey($project, 'pricing.cta', 'Get started');

    runMicroBatchJob([$title->id, $cta->id], AiProcessingMode::Batch);

    $batch = AiTranslationBatch::query()->sole();
    $leader = $batch->items()->get()->first(fn (AiTranslationBatchItem $item): bool => $item->isRequestLeader());
    expect($leader)->not->toBeNull();

    $partialGateway = new class($leader->customId(), (string) $title->id) implements AiBatchGateway
    {
        public function __construct(private string $customId, private string $titleId) {}

        public function submit(AiProviderCredentials $credentials, array $requests, string $submissionToken): string
        {
            return 'batch_partial';
        }

        public function findSubmitted(AiProviderCredentials $credentials, string $submissionToken, CarbonInterface $since, array $customIds): ?string
        {
            return null;
        }

        public function state(AiProviderCredentials $credentials, string $batchId): AiBatchState
        {
            return AiBatchState::Ended;
        }

        public function cancel(AiProviderCredentials $credentials, string $batchId): void {}

        public function results(AiProviderCredentials $credentials, string $batchId): array
        {
            return [
                $this->customId => AiBatchItemResult::fromJson(
                    json_encode(['translations' => [['id' => $this->titleId, 'translated_value' => 'Preise', 'question' => null]]], JSON_THROW_ON_ERROR),
                    new AiTokenUsage(100, 30),
                    'req_partial',
                ),
            ];
        }

        public function discard(AiProviderCredentials $credentials, string $batchId): void {}
    };

    $factory = Mockery::mock(AiBatchGatewayFactory::class);
    $factory->shouldReceive('gateway')->andReturn($partialGateway);
    $factory->shouldReceive('supports')->andReturnTrue();
    app()->instance(AiBatchGatewayFactory::class, $factory);

    app(AiTranslationBatchService::class)->poll($batch);

    expect(latestGerman($title))->toBe('Preise')
        ->and(latestGerman($cta))->toBeNull();

    $titleItem = $batch->items()->where('translation_key_id', $title->id)->sole();
    $ctaItem = $batch->items()->where('translation_key_id', $cta->id)->sole();
    expect($titleItem->status)->toBe(AiTranslationBatchItemStatus::Completed)
        ->and($ctaItem->status)->toBe(AiTranslationBatchItemStatus::Fallback);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job): bool => $job->translationKeyIds === [$cta->id]
        && $job->processingMode === AiProcessingMode::Standard);
});

test('provider batch API mode marks unknown-ID-only group responses as failed and falls back all keys solo', function (): void {
    Queue::fake();
    $project = microBatchProject();
    $title = microBatchKey($project, 'pricing.title', 'Pricing');
    $cta = microBatchKey($project, 'pricing.cta', 'Get started');

    runMicroBatchJob([$title->id, $cta->id], AiProcessingMode::Batch);

    $batch = AiTranslationBatch::query()->sole();
    $leader = $batch->items()->get()->first(fn (AiTranslationBatchItem $item): bool => $item->isRequestLeader());
    expect($leader)->not->toBeNull();

    $badGateway = new class($leader->customId()) implements AiBatchGateway
    {
        public function __construct(private string $customId) {}

        public function submit(AiProviderCredentials $credentials, array $requests, string $submissionToken): string
        {
            return 'batch_bad';
        }

        public function findSubmitted(AiProviderCredentials $credentials, string $submissionToken, CarbonInterface $since, array $customIds): ?string
        {
            return null;
        }

        public function state(AiProviderCredentials $credentials, string $batchId): AiBatchState
        {
            return AiBatchState::Ended;
        }

        public function cancel(AiProviderCredentials $credentials, string $batchId): void {}

        public function results(AiProviderCredentials $credentials, string $batchId): array
        {
            return [
                $this->customId => AiBatchItemResult::fromJson(
                    json_encode(['translations' => [['id' => '999999', 'translated_value' => 'Bogus', 'question' => null]]], JSON_THROW_ON_ERROR),
                    new AiTokenUsage(100, 30),
                    'req_bad',
                ),
            ];
        }

        public function discard(AiProviderCredentials $credentials, string $batchId): void {}
    };

    $factory = Mockery::mock(AiBatchGatewayFactory::class);
    $factory->shouldReceive('gateway')->andReturn($badGateway);
    $factory->shouldReceive('supports')->andReturnTrue();
    app()->instance(AiBatchGatewayFactory::class, $factory);

    app(AiTranslationBatchService::class)->poll($batch);

    $record = AiUsageRecord::query()->sole();
    expect($record->status)->toBe(AiUsageStatus::Failed)
        ->and($record->error_code)->toBe('malformed_response')
        ->and($batch->items()->where('status', AiTranslationBatchItemStatus::Fallback)->count())->toBe(2);

    // Execute the pushed fallback job and confirm it runs solo (2 usage records, not 1 re-batched group).
    $fallbackJob = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    $fallbackJob->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));

    expect(latestGerman($title))->toBe('[mock] Pricing')
        ->and(latestGerman($cta))->toBe('[mock] Get started')
        ->and(AiUsageRecord::query()->where('status', AiUsageStatus::Succeeded)->count())->toBe(2);
});

test('disabling micro_batch config reverts both modes to one request per key', function (): void {
    Queue::fake();
    config()->set('ai_translation.micro_batch.enabled', false);
    $project = microBatchProject();
    $a = microBatchKey($project, 'nav.home', 'Home');
    $b = microBatchKey($project, 'nav.docs', 'Docs');

    runMicroBatchJob([$a->id, $b->id], AiProcessingMode::Standard);

    expect(AiUsageRecord::query()->count())->toBe(2)
        ->and(AiUsageRecord::query()->whereNotNull('translation_key_id')->count())->toBe(2);
});

test('a micro-batch interrupted mid-request leaves no hold once the job has failed', function (): void {
    Queue::fake();
    $team = billedTeam();
    $project = microBatchProject($team);
    $a = microBatchKey($project, 'nav.home', 'Home');
    $b = microBatchKey($project, 'nav.docs', 'Docs');

    $prefix = 'interrupted';
    $groupKey = "standard:{$prefix}:group:{$a->id}:".substr(hash('sha256', "{$a->id},{$b->id}"), 0, 16);
    $otherJobsKey = "standard:{$prefix}:group:999999:0123456789abcdef";
    foreach ([$groupKey, $otherJobsKey] as $key) {
        CreditHold::query()->create([
            'team_id' => $team->id,
            'key' => $key,
            'amount_usd_micros' => 100,
            'status' => CreditHoldStatus::Held,
            'expires_at' => now()->addHour(),
        ]);
    }

    $job = new BatchTranslateTranslationKeysJob([$a->id, $b->id], language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard, spendKeyPrefix: $prefix);
    unserialize(serialize($job))->failed(new RuntimeException('timed out'));

    expect(CreditHold::query()->held()->pluck('key')->all())->toBe([$otherJobsKey]);
});

function replayMicroBatchJob(BatchTranslateTranslationKeysJob $job): void
{
    unserialize(serialize($job))->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));
}

test('a replay after the stored values were removed never charges a group again, whatever its members', function (): void {
    Queue::fake();
    $project = microBatchProject(billedTeam());
    $keys = array_map(fn (string $name): TranslationKey => microBatchKey($project, "nav.{$name}", $name), ['alpha', 'beta', 'gamma']);
    $ids = array_map(fn (TranslationKey $key): int => $key->id, $keys);
    $job = new BatchTranslateTranslationKeysJob($ids, language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard);
    $job->captureTargetVersions();
    Prism::fake([batchStructuredFake(array_map(fn (int $id): array => ['id' => (string) $id, 'translated_value' => "DE {$id}", 'question' => null], $ids))]);
    replayMicroBatchJob($job);
    expect(latestGerman($keys[0]))->toBe("DE {$ids[0]}");

    TranslationValue::query()->whereIn('translation_key_id', array_slice($ids, 0, 2))->where('language_code', language_token('de'))->delete();
    $fake = Prism::fake([]);
    replayMicroBatchJob($job);

    $fake->assertCallCount(0);
    expect(AiUsageRecord::query()->count())->toBe(1);

    // Neither pruning nor a replay through the batch API forgets what was paid.
    $this->travel(2)->days();
    (new AiTranslationOutput)->pruneAll();
    $batchJob = new BatchTranslateTranslationKeysJob($ids, language_token('de'), language_token('en'), processingMode: AiProcessingMode::Batch, spendKeyPrefix: (fn (): string => $this->spendKeyPrefix)->call($job));
    replayMicroBatchJob($batchJob);
    expect(AiTranslationBatchItem::query()->count())->toBe(0);
    replayMicroBatchJob(Queue::pushed(BatchTranslateTranslationKeysJob::class)->last());

    $fake->assertCallCount(0);
    expect(AiUsageRecord::query()->count())->toBe(1);

    $this->travel(30)->days();
    (new AiTranslationOutput)->pruneAll();
    expect(AiTranslationOutput::query()->count())->toBe(0);
});

test('a paid output behind the lock of a killed worker is written once the lock has expired', function (): void {
    Queue::fake();
    $project = microBatchProject(billedTeam());
    $keys = [microBatchKey($project, 'nav.alpha', 'Alpha'), microBatchKey($project, 'nav.beta', 'Beta')];
    $job = new BatchTranslateTranslationKeysJob([$keys[0]->id, $keys[1]->id], language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard, spendKeyPrefix: 'killed');
    foreach ($keys as $key) {
        AiTranslationOutput::query()->create([
            'spend_key' => "standard:killed:{$key->id}",
            'source_value_id' => TranslationValue::query()->where('translation_key_id', $key->id)->value('id'),
            'target_version' => 0,
            'response' => json_encode(['group' => true, 'translated_value' => "{$key->key} DE"]),
        ]);
        $key->acquireAutotranslateLock(language_token('de'));
    }
    $fake = Prism::fake([]);

    replayMicroBatchJob($job);

    $continuations = Queue::pushed(BatchTranslateTranslationKeysJob::class);
    expect($continuations)->toHaveCount(2)
        ->and($continuations->every(fn (BatchTranslateTranslationKeysJob $queued): bool => now()->diffInSeconds($queued->delay) > 300))->toBeTrue();

    $this->travel(TranslationKey::AUTOTRANSLATE_LOCK_TTL_SECONDS + 1)->seconds();
    $continuations->each(fn (BatchTranslateTranslationKeysJob $queued) => replayMicroBatchJob($queued));

    expect(latestGerman($keys[0]))->toBe('nav.alpha DE')
        ->and(latestGerman($keys[1]))->toBe('nav.beta DE');
    $fake->assertCallCount(0);
});

test('a job queued before grouping existed keeps sending one request per key', function (): void {
    $job = new BatchTranslateTranslationKeysJob([1], language_token('de'), language_token('en'));
    $payload = $job->__serialize();
    $property = "\0".BatchTranslateTranslationKeysJob::class."\0allowMicroBatching";
    $allowsGroups = fn (array $values): bool => (function () use ($values): bool {
        $this->__unserialize($values);

        return $this->allowMicroBatching;
    })->call((new ReflectionClass(BatchTranslateTranslationKeysJob::class))->newInstanceWithoutConstructor());

    expect($payload)->toHaveKey($property)
        ->and($allowsGroups($payload))->toBeTrue()
        ->and($allowsGroups(array_diff_key($payload, [$property => true])))->toBeFalse();
});

test('a written sibling whose source changed is translated again even when the next write crashes', function (): void {
    Queue::fake();
    $project = microBatchProject(billedTeam());
    $a = microBatchKey($project, 'nav.alpha', 'Alpha');
    $b = microBatchKey($project, 'nav.beta', 'Beta');
    $lockWasFree = null;
    TranslationValue::creating(function (TranslationValue $value) use ($a, &$lockWasFree): void {
        if ($value->translation_value === 'Alpha-DE') {
            TranslationValue::factory()->create(['translation_key_id' => $a->id, 'language_code' => language_token('en'), 'translation_value' => 'Alpha 2', 'version' => 2]);
        }
        if ($value->translation_value === 'Beta-DE') {
            $lockWasFree = $a->acquireAutotranslateLock(language_token('de'));

            throw new Error('worker killed');
        }
    });
    Prism::fake([batchStructuredFake([
        ['id' => (string) $a->id, 'translated_value' => 'Alpha-DE', 'question' => null],
        ['id' => (string) $b->id, 'translated_value' => 'Beta-DE', 'question' => null],
    ])]);

    expect(fn () => runMicroBatchJob([$a->id, $b->id], AiProcessingMode::Standard))->toThrow(Error::class);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $queued): bool => $queued->translationKeyIds === [$a->id]);
    expect($lockWasFree)->toBeTrue();
});

test('a finished retry releases the hold of an interrupted group with other members', function (): void {
    Queue::fake();
    $team = billedTeam();
    $project = microBatchProject($team);
    $a = microBatchKey($project, 'nav.alpha', 'Alpha');
    $b = microBatchKey($project, 'nav.beta', 'Beta');
    CreditHold::query()->create(['team_id' => $team->id, 'key' => "standard:retry:group:{$a->id}:other", 'amount_usd_micros' => 100, 'status' => CreditHoldStatus::Held, 'expires_at' => now()->addHour()]);
    Prism::fake([batchStructuredFake([
        ['id' => (string) $a->id, 'translated_value' => 'Alpha-DE', 'question' => null],
        ['id' => (string) $b->id, 'translated_value' => 'Beta-DE', 'question' => null],
    ])]);

    replayMicroBatchJob(new BatchTranslateTranslationKeysJob([$a->id, $b->id], language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard, spendKeyPrefix: 'retry'));

    expect(CreditHold::query()->held()->count())->toBe(0)
        ->and(latestGerman($b))->toBe('Beta-DE');
});

test('a batch job past its time limit still sends its first group and leaves the rest to the next job', function (): void {
    Queue::fake();
    $project = microBatchProject();
    $ids = array_map(fn (string $name): int => microBatchKey($project, $name, 'Text')->id, ['nav.a', 'nav.b', 'footer.a', 'footer.b']);
    $job = new class($ids, language_token('de'), language_token('en'), maxDurationSeconds: 5) extends BatchTranslateTranslationKeysJob
    {
        private int $calls = 0;

        /** Runs out of time once all keys are read. */
        protected function now(): float
        {
            return $this->calls++ < 5 ? 0.0 : 100.0;
        }
    };
    $job->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));

    expect(AiTranslationBatchItem::query()->orderBy('translation_key_id')->pluck('translation_key_id')->all())->toBe(array_slice($ids, 0, 2));
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $queued): bool => $queued->translationKeyIds === array_slice($ids, 2));
});

test('a group whose shared prompt cannot be built is sent key by key', function (): void {
    Queue::fake();
    $project = microBatchProject();
    $ids = [microBatchKey($project, 'nav.a', 'A')->id, microBatchKey($project, 'nav.b', 'B')->id];
    $service = Mockery::mock(app(AiTranslationService::class))->makePartial();
    $service->shouldReceive('prepareBatchPrompt')->andThrow(new RuntimeException('no prompt'));
    app()->instance(AiTranslationService::class, $service);

    runMicroBatchJob($ids, AiProcessingMode::Batch);

    $items = AiTranslationBatchItem::query()->get();
    expect($items)->toHaveCount(2)
        ->and($items->whereNotNull('request_leader_id'))->toHaveCount(0);
});

test('an answer in the wrong shape is unusable and keeps its token usage', function (): void {
    $usage = new AiTokenUsage(100, 30);
    $single = AiBatchItemResult::fromJson('{"translated_value":"Hallo","question":null}', $usage, 'req');
    $group = AiBatchItemResult::fromJson('{"translations":[{"id":"7","translated_value":"Hallo","question":null}]}', $usage, 'req');

    expect($single->forSingleKey()->translatedValue)->toBe('Hallo')
        ->and($single->forGroup([7])->errorCode)->toBe('malformed_response')
        ->and($single->forGroup([7])->translatedValue)->toBeNull()
        ->and($group->forGroup([7])->batchTranslations)->toHaveKey(7)
        ->and($group->forSingleKey()->errorCode)->toBe('malformed_response')
        ->and($group->forSingleKey()->batchTranslations)->toBeNull()
        ->and($group->forSingleKey()->usage)->toBe($usage)
        ->and(AiBatchItemResult::fromJson('{"translations":[{"id":"7-extra","translated_value":"Falsch"},{"id":"7","translated_value":"Hallo"}]}', $usage, 'req')->batchTranslations[7]['translated_value'])->toBe('Hallo');
});

test('paid but unwritten siblings are not charged again when the job is replayed after pruning', function (): void {
    Queue::fake();
    $project = microBatchProject(billedTeam());
    $keys = array_map(fn (string $name): TranslationKey => microBatchKey($project, "nav.{$name}", $name), ['alpha', 'beta', 'gamma']);
    $ids = array_map(fn (TranslationKey $key): int => $key->id, $keys);
    TranslationValue::creating(function (TranslationValue $value) use ($ids): void {
        if ($value->translation_value === "DE {$ids[1]}") {
            throw new Error('worker killed');
        }
    });
    Prism::fake([batchStructuredFake(array_map(fn (int $id): array => ['id' => (string) $id, 'translated_value' => "DE {$id}", 'question' => null], $ids))]);
    $job = new BatchTranslateTranslationKeysJob($ids, language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard);
    $job->captureTargetVersions();
    expect(fn () => replayMicroBatchJob($job))->toThrow(Error::class);

    $this->travel(2)->days();
    $this->artisan('model:prune', ['--model' => [AiTranslationOutput::class]])->assertSuccessful();
    expect(AiTranslationOutput::query()->pluck('response')->unique()->all())->toBe(['']);
    $fake = Prism::fake([]);
    replayMicroBatchJob($job);

    $fake->assertCallCount(0);
    expect(AiUsageRecord::query()->count())->toBe(1);
});

test('a retried job waits for the locks its killed worker left on an unpaid group', function (int $attempt, int $continuations): void {
    Queue::fake();
    $project = microBatchProject(billedTeam());
    $keys = [microBatchKey($project, 'nav.alpha', 'Alpha'), microBatchKey($project, 'nav.beta', 'Beta')];
    $ids = array_map(fn (TranslationKey $key): int => $key->id, $keys);
    foreach ($keys as $key) {
        $key->acquireAutotranslateLock(language_token('de'));
    }
    $job = (new BatchTranslateTranslationKeysJob($ids, language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $fake = Prism::fake([]);

    $job->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));

    $fake->assertCallCount(0);
    $queued = Queue::pushed(BatchTranslateTranslationKeysJob::class);
    expect($queued)->toHaveCount($continuations);
    if ($continuations === 0) {
        return;
    }

    expect($queued->sole()->translationKeyIds)->toBe($ids);
    $this->travel(TranslationKey::AUTOTRANSLATE_LOCK_TTL_SECONDS + 1)->seconds();
    Prism::fake([batchStructuredFake(array_map(fn (int $id): array => ['id' => (string) $id, 'translated_value' => "DE {$id}", 'question' => null], $ids))]);
    replayMicroBatchJob($queued->sole());
    expect(latestGerman($keys[1]))->toBe("DE {$ids[1]}");
})->with(['first attempt: another job has the keys' => [1, 0], 'retry' => [2, 1]]);

test('a huge job plans only its first keys and still translates the others', function (): void {
    Queue::fake();
    $project = microBatchProject();
    $ids = array_map(fn (int $number): int => microBatchKey($project, "nav.{$number}", "Text {$number}")->id, range(1, 503));

    runMicroBatchJob($ids, AiProcessingMode::Standard);

    expect(TranslationValue::query()->whereIn('translation_key_id', $ids)->where('language_code', language_token('de'))->count())->toBe(503)
        ->and(AiUsageRecord::query()->count())->toBe(50 + 3);
});

test('a retried job waits for the lock of a key whose group shrank to it', function (): void {
    Queue::fake();
    $project = microBatchProject(billedTeam());
    $a = microBatchKey($project, 'nav.alpha', 'Alpha');
    $b = microBatchKey($project, 'nav.beta', 'Beta');
    $job = (new BatchTranslateTranslationKeysJob([$a->id, $b->id], language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard))->captureTargetVersions()->withFakeQueueInteractions();
    $job->job->attempts = 2;
    $a->acquireAutotranslateLock(language_token('de'));
    $b->acquireAutotranslateLock(language_token('de'));
    TranslationValue::factory()->create(['translation_key_id' => $a->id, 'language_code' => language_token('de'), 'translation_value' => 'Von Hand', 'version' => 1]);
    Prism::fake([]);

    $job->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));

    $this->travel(TranslationKey::AUTOTRANSLATE_LOCK_TTL_SECONDS + 1)->seconds();
    Prism::fake([soloStructuredFake('Beta-DE')]);
    Queue::pushed(BatchTranslateTranslationKeysJob::class)->each(fn (BatchTranslateTranslationKeysJob $queued) => replayMicroBatchJob($queued));

    expect(latestGerman($a))->toBe('Von Hand')
        ->and(latestGerman($b))->toBe('Beta-DE');
});
