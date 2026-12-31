<?php

use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Exceptions\AiOutputTruncatedException;
use App\Modules\Translations\Exceptions\RateLimitException;
use App\Modules\Translations\Exceptions\TranslationKeyBatchFailureException;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\CreateAutomaticTranslationPullRequestJob;
use App\Modules\Translations\Models\AiTranslationOutput;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationRepair;
use App\Modules\Translations\Models\TranslationSyncRun;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\ActiveTranslationTracker;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\Qa\TranslationRepairService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use App\Modules\Translations\Services\TranslationSyncRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

function autotranslateLockKey(TranslationKey $translationKey, string $language): string
{
    return "translation-key:{$translationKey->project_id}:{$translationKey->id}:auto-translate:{$language}";
}

function expectAutotranslateLock(TranslationKey $translationKey, string $language, bool $acquired = true): void
{
    $lockKey = autotranslateLockKey($translationKey, $language);

    Redis::shouldReceive('command')
        ->once()
        ->with('set', [$lockKey, '1', ['EX' => 330, 'NX']])
        ->andReturn($acquired);

    if ($acquired) {
        Redis::shouldReceive('command')
            ->once()
            ->with('del', [$lockKey])
            ->andReturn(1);

        return;
    }

    Redis::shouldNotReceive('command')
        ->with('del', Mockery::any());
}

test('it creates ai translation values for a batch', function () {
    $translationKey = TranslationKey::factory()->create();

    expectAutotranslateLock($translationKey, language_token('fr'));
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $job = new BatchTranslateTranslationKeysJob([
        $translationKey->id,
    ], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service
        ->shouldReceive('translateFromLanguage')
        ->once()
        ->withArgs(function (TranslationKey $key, string $sourceLanguage, string $targetLanguage) use ($translationKey): bool {
            $active = app(ActiveTranslationTracker::class)->activeLanguages([$key->project_id => [$targetLanguage]]);
            expect($active)->toBe([$key->project_id => [$targetLanguage => true]]);

            return $key->is($translationKey)
                && $sourceLanguage === language_token('en')
                && $targetLanguage === language_token('fr');
        })
        ->andReturn([
            'translated_value' => 'Bonjour',
            'terms' => [],
            'examples' => [],
        ]);

    $job->handle($service, new TranslationValueRepository);

    expect(app(ActiveTranslationTracker::class)->activeLanguages([$translationKey->project_id => [language_token('fr')]]))->toBe([]);

    $this->assertDatabaseHas('translation_values', [
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('fr'),
        'translation_value' => 'Bonjour',
        'is_ai_translation' => 1,
        'version' => 1,
    ]);
});

test('it releases dispatch lock after successful translation', function () {
    $translationKey = TranslationKey::factory()->create();

    expectAutotranslateLock($translationKey, language_token('fr'));
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $job = new BatchTranslateTranslationKeysJob([
        $translationKey->id,
    ], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service
        ->shouldReceive('translateFromLanguage')
        ->once()
        ->andReturn([
            'translated_value' => 'Bonjour',
            'terms' => [],
            'examples' => [],
        ]);

    $dispatchLockService = new class extends TranslationDispatchLockService
    {
        /** @var list<array{key_id: int, language: string}> */
        public array $released = [];

        public function release(int $translationKeyId, string $targetLanguage): void
        {
            $this->released[] = ['key_id' => $translationKeyId, 'language' => $targetLanguage];
        }
    };

    $job->handle($service, new TranslationValueRepository, translationDispatchLockService: $dispatchLockService);

    expect($dispatchLockService->released)->toBe([
        ['key_id' => $translationKey->id, 'language' => language_token('fr')],
    ]);
});

test('it reports failures and continues processing remaining keys', function () {
    Exceptions::fake();

    $successKey = TranslationKey::factory()->create();
    $failKey = TranslationKey::factory()->create();

    expectAutotranslateLock($successKey, language_token('fr'));
    expectAutotranslateLock($failKey, language_token('fr'));

    TranslationValue::factory()->create([
        'translation_key_id' => $successKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $failKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Goodbye',
        'version' => 0,
    ]);

    $job = new BatchTranslateTranslationKeysJob([
        $successKey->id,
        $failKey->id,
    ], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service
        ->shouldReceive('translateFromLanguage')
        ->twice()
        ->andReturnUsing(function (TranslationKey $key) use ($failKey): array {
            if ($key->is($failKey)) {
                throw new RuntimeException('Boom');
            }

            return [
                'translated_value' => 'Bonjour',
                'terms' => [],
                'examples' => [],
            ];
        });

    $job->handle($service, new TranslationValueRepository);

    Exceptions::assertReported(function (TranslationKeyBatchFailureException $exception) use ($failKey): bool {
        return $exception->translationKeyId() === $failKey->id
            && $exception->targetLanguage() === language_token('fr')
            && $exception->defaultLanguage() === language_token('en')
            && $exception->getPrevious() instanceof RuntimeException
            && $exception->getPrevious()?->getMessage() === 'Boom';
    });

    $this->assertDatabaseHas('translation_values', [
        'translation_key_id' => $successKey->id,
        'language_code' => language_token('fr'),
        'is_ai_translation' => 1,
    ]);
});

test('a queued job preserves a manual target written before or during translation', function (bool $duringTranslation, int $version) {
    Exceptions::fake();

    $key = TranslationKey::factory()->create();
    $source = language_token('en');
    $target = language_token('fr');

    TranslationValue::factory()->for($key)->forLanguage($source)->create(['translation_value' => 'Hello']);
    expectAutotranslateLock($key, $target);

    $writeHumanValue = fn () => TranslationValue::factory()->for($key)->forLanguage($target)->create([
        'translation_value' => 'Handwritten French',
        'version' => $version,
        'is_ai_translation' => false,
    ]);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    if ($duringTranslation) {
        $service->shouldReceive('translateFromLanguage')->once()->andReturnUsing(function () use ($writeHumanValue): array {
            $writeHumanValue();

            return ['translated_value' => 'Generated French'];
        });
    } else {
        $writeHumanValue();
        $service->shouldNotReceive('translateFromLanguage');
    }

    $lockService = Mockery::mock(TranslationDispatchLockService::class);
    $lockService->shouldReceive('release')->once()->with($key->id, $target);

    $job = new BatchTranslateTranslationKeysJob([$key->id], $target, $source, processingMode: AiProcessingMode::Standard);
    $job->handle($service, new TranslationValueRepository, $lockService);

    $targets = $key->translationValues()->where('language_code', $target)->get();
    expect($targets)->toHaveCount(1)
        ->and($targets->first()->translation_value)->toBe('Handwritten French')
        ->and($targets->first()->version)->toBe($version);
    Exceptions::assertNothingReported();
})->with([
    'before the worker starts' => [false, 1],
    'during AI with version one' => [true, 1],
    'during AI with version zero' => [true, 0],
]);

test('a queued job fills missing targets and revises outdated ones unless a human edits them', function (?bool $storedIsAi, bool $humanEditDuringTranslation, string $expectedLatest) {
    Exceptions::fake();

    $key = TranslationKey::factory()->create();
    $source = language_token('en');
    $target = language_token('fr');
    $values = TranslationValue::factory()->for($key);
    $sourceValue = $values->forLanguage($source)->create(['translation_value' => 'Hello', 'version' => 1]);
    if ($storedIsAi !== null) {
        TranslationValue::factory()->for($key)->forLanguage($target)->create([
            'translation_value' => 'Stored French',
            'version' => 1,
            'is_ai_translation' => $storedIsAi,
            'source_value_id' => $sourceValue->id,
        ]);
    }
    if ($storedIsAi === true) {
        $values->forLanguage($source)->create(['translation_value' => 'Hello again', 'version' => 2]);
    }
    expectAutotranslateLock($key, $target);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    if ($storedIsAi === false) {
        $service->shouldNotReceive('translateFromLanguage');
    } else {
        $service->shouldReceive('translateFromLanguage')->once()->andReturnUsing(function () use ($humanEditDuringTranslation, $key, $target, $storedIsAi): array {
            if ($humanEditDuringTranslation) {
                TranslationValue::factory()->for($key)->forLanguage($target)->create([
                    'translation_value' => 'Handwritten French',
                    'version' => $storedIsAi === null ? 1 : 2,
                    'is_ai_translation' => false,
                ]);
            }

            return ['translated_value' => 'Generated French'];
        });
    }

    $lockService = Mockery::mock(TranslationDispatchLockService::class);
    $lockService->shouldReceive('release')->with($key->id, $target);

    $job = new BatchTranslateTranslationKeysJob([$key->id], $target, $source, processingMode: AiProcessingMode::Standard);
    $job->handle($service, new TranslationValueRepository, $lockService);

    $latest = $key->translationValues()->where('language_code', $target)->orderByDesc('version')->first();
    expect($latest->translation_value)->toBe($expectedLatest);
    Exceptions::assertNothingReported();
})->with([
    'current human target is kept' => [false, false, 'Stored French'],
    'outdated AI target is replaced' => [true, false, 'Generated French'],
    'missing target is filled' => [null, false, 'Generated French'],
    'human edit during translation wins' => [true, true, 'Handwritten French'],
]);

test('a normal job only revises a human target that has an outdated source', function (bool $humanAfterSource, string $expectedLatest) {
    Exceptions::fake();
    $key = TranslationKey::factory()->create();
    $source = language_token('en');
    $target = language_token('de');
    $oldSource = TranslationValue::factory()->for($key)->forLanguage($source)->create(['translation_value' => 'Hi', 'version' => 1]);
    $human = fn (TranslationValue $original) => TranslationValue::factory()->for($key)->forLanguage($target)->create([
        'source_value_id' => $original->id,
        'translation_value' => 'Hallo (human)',
        'version' => 1,
        'is_ai_translation' => false,
    ]);
    if (! $humanAfterSource) {
        $human($oldSource);
    }
    $newSource = TranslationValue::factory()->for($key)->forLanguage($source)->create(['translation_value' => 'Hello there', 'version' => 2]);
    if ($humanAfterSource) {
        $human($newSource);
    }
    expectAutotranslateLock($key, $target);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    if ($humanAfterSource) {
        $service->shouldNotReceive('translateFromLanguage');
    } else {
        $service->shouldReceive('translateFromLanguage')->once()->andReturn(['translated_value' => 'Hallo (AI)']);
    }

    (new BatchTranslateTranslationKeysJob([$key->id], $target, $source, processingMode: AiProcessingMode::Standard))->handle($service, new TranslationValueRepository);

    $latest = $key->translationValues()->where('language_code', $target)->orderByDesc('version')->first();
    expect($latest->translation_value)->toBe($expectedLatest);
    Exceptions::assertNothingReported();
})->with([
    'written for the current source' => [true, 'Hallo (human)'],
    'stale against a newer source' => [false, 'Hallo (AI)'],
]);

test('a job queued before a source change retranslates a stale human target', function () {
    Exceptions::fake();
    $key = TranslationKey::factory()->create();
    $source = language_token('en');
    $target = language_token('de');
    $oldSource = TranslationValue::factory()->for($key)->forLanguage($source)->create(['translation_value' => 'Hello', 'version' => 1]);
    TranslationValue::factory()->for($key)->forLanguage($target)->create([
        'translation_value' => 'Hallo (human)',
        'source_value_id' => $oldSource->id,
        'version' => 1,
    ]);
    $job = new BatchTranslateTranslationKeysJob([$key->id], $target, $source, processingMode: AiProcessingMode::Standard);
    TranslationValue::factory()->for($key)->forLanguage($source)->create(['translation_value' => 'Hello there, stranger', 'version' => 2]);
    expectAutotranslateLock($key, $target);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('translateFromLanguage')->once()->andReturn(['translated_value' => 'Hallo, Fremder (AI)']);

    $job->handle($service, new TranslationValueRepository);

    $latest = $key->translationValues()->where('language_code', $target)->orderByDesc('version')->first();
    expect($latest->translation_value)->toBe('Hallo, Fremder (AI)');
});

test('a context change during translation queues a follow-up only if the source changed', function (bool $sourceChanged) {
    Queue::fake();
    $key = TranslationKey::factory()->create(['context' => 'old.vue:1']);
    $source = language_token('en');
    $target = language_token('fr');
    TranslationValue::factory()->for($key)->forLanguage($source)->create(['translation_value' => 'Hello', 'version' => 1]);
    expectAutotranslateLock($key, $target);

    $dispatchLocks = Mockery::mock(TranslationDispatchLockService::class);
    $dispatchLocks->shouldReceive('release')->once()->with($key->id, $target);
    $dispatchLocks->shouldReceive('reserve')->times((int) $sourceChanged)->with($key->id, $target)->andReturnTrue();
    $translator = Mockery::mock(AiTranslationService::class);
    $translator->shouldReceive('forgetOutput');
    $translator->shouldReceive('bindOutput');
    $translator->shouldReceive('keptOutput')->andReturnNull();
    $translator->shouldReceive('wasPaid')->andReturnFalse();
    $translator->shouldReceive('translateFromLanguage')->once()->andReturnUsing(function () use ($key, $source, $sourceChanged): array {
        $key->forceFill(['context' => 'new.vue:2'])->save();
        if ($sourceChanged) {
            TranslationValue::factory()->for($key)->forLanguage($source)->create(['translation_value' => 'Hello again', 'version' => 2]);
        }

        return ['translated_value' => 'Bonjour'];
    });

    (new BatchTranslateTranslationKeysJob([$key->id], $target, $source, processingMode: AiProcessingMode::Standard))->handle($translator, new TranslationValueRepository, $dispatchLocks);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, (int) $sourceChanged);
    expect(app(ActiveTranslationTracker::class)->activeLanguages([$key->project_id => [$target]]))
        ->toBe($sourceChanged ? [$key->project_id => [$target => true]] : []);
})->with([
    'context only' => [false],
    'source changed too' => [true],
]);

test('it refreshes existing target language values when the source changed', function () {
    $translationKey = TranslationKey::factory()->create();

    expectAutotranslateLock($translationKey, language_token('fr'));
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    $oldSource = TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hi',
        'version' => 0,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('fr'),
        'translation_value' => 'Salut',
        'source_value_id' => $oldSource->id,
        'version' => 1,
        'is_ai_translation' => true,
    ]);

    $job = new BatchTranslateTranslationKeysJob([
        $translationKey->id,
    ], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service
        ->shouldReceive('translateFromLanguage')
        ->once()
        ->andReturn([
            'translated_value' => 'Bonjour',
            'terms' => [],
            'examples' => [],
        ]);

    $job->handle($service, new TranslationValueRepository);

    $this->assertDatabaseHas('translation_values', [
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('fr'),
        'translation_value' => 'Bonjour',
        'version' => 2,
        'is_ai_translation' => 1,
    ]);
});

test('it no-ops when the batch is empty', function () {
    $job = new BatchTranslateTranslationKeysJob([], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldNotReceive('translateFromLanguage');

    $job->handle($service, new TranslationValueRepository);

    $this->assertDatabaseCount('translation_values', 0);
});

test('it skips translation when the lock is already held', function () {
    $translationKey = TranslationKey::factory()->create();

    expectAutotranslateLock($translationKey, language_token('fr'), false);
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $job = new BatchTranslateTranslationKeysJob([
        $translationKey->id,
    ], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldNotReceive('translateFromLanguage');

    $job->handle($service, new TranslationValueRepository);

    $this->assertDatabaseMissing('translation_values', [
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('fr'),
    ]);
});

test('it fails when the target language is falsy', function () {
    $job = new BatchTranslateTranslationKeysJob([123], '', language_token('en'));

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();

    expect(fn () => $job->handle($service, new TranslationValueRepository))
        ->toThrow(InvalidArgumentException::class);
});

test('it requeues remaining keys when the time limit is reached', function () {
    Queue::fake();

    $firstKey = TranslationKey::factory()->create();
    $secondKey = TranslationKey::factory()->create();

    expectAutotranslateLock($firstKey, language_token('fr'));
    $reservation = "translation-key:{$secondKey->id}:auto-translate:dispatch-lock:".sha1(language_token('fr'));
    Redis::shouldReceive('command')->once()->with('set', [$reservation, '1', ['EX' => config('ai_translation.dispatch_lock_ttl_seconds')]]);

    TranslationValue::factory()->create([
        'translation_key_id' => $firstKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $secondKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'World',
        'version' => 0,
    ]);

    $job = new class([$firstKey->id, $secondKey->id], language_token('fr'), language_token('en'), 1, AiProcessingMode::Standard, syncRunId: 55) extends BatchTranslateTranslationKeysJob
    {
        /** @var list<float> */
        public array $times = [];

        protected function now(): float
        {
            return array_shift($this->times) ?? 0.0;
        }
    };

    $job->times = [0.0, 0.0, 2.0];

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service
        ->shouldReceive('translateFromLanguage')
        ->once()
        ->andReturn([
            'translated_value' => 'Bonjour',
            'terms' => [],
            'examples' => [],
        ]);

    $job->handle($service, new TranslationValueRepository);

    $targets = [$secondKey->project_id => [language_token('fr')]];
    expect(app(ActiveTranslationTracker::class)->activeLanguages($targets))->toBe([
        $secondKey->project_id => [language_token('fr') => true],
    ]);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($secondKey): bool {
        return $dispatched->translationKeyIds === [$secondKey->id]
            && $dispatched->targetLanguage === language_token('fr')
            && $dispatched->defaultLanguage === language_token('en')
            && $dispatched->maxDurationSeconds === 1
            && $dispatched->syncRunId === 55;
    });
});

test('it delays follow-up dispatch when rate limited', function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2025-01-01 00:00:00'));

    $translationKey = TranslationKey::factory()->create();

    expectAutotranslateLock($translationKey, language_token('fr'));
    $reservation = "translation-key:{$translationKey->id}:auto-translate:dispatch-lock:".sha1(language_token('fr'));
    Redis::shouldReceive('command')->once()->with('set', [$reservation, '1', ['EX' => config('ai_translation.dispatch_lock_ttl_seconds') + 125]]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $job = new class([$translationKey->id], language_token('fr'), language_token('en'), 120, AiProcessingMode::Standard, syncRunId: 77) extends BatchTranslateTranslationKeysJob
    {
        protected function jitterSeconds(): int
        {
            return 5;
        }
    };

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service
        ->shouldReceive('translateFromLanguage')
        ->once()
        ->andThrow(new RateLimitException(retryAfterSeconds: 120));

    $dispatchLockService = new class extends TranslationDispatchLockService
    {
        /** @var list<int> */
        public array $released = [];

        public function release(int $translationKeyId, string $targetLanguage): void
        {
            $this->released[] = $translationKeyId;
        }
    };

    $job->handle($service, new TranslationValueRepository, translationDispatchLockService: $dispatchLockService);

    $expectedDelay = now()->addSeconds(125);

    $targets = [$translationKey->project_id => [language_token('fr')]];
    expect(app(ActiveTranslationTracker::class)->activeLanguages($targets))->toBe([
        $translationKey->project_id => [language_token('fr') => true],
    ]);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($translationKey, $expectedDelay): bool {
        if ($dispatched->translationKeyIds !== [$translationKey->id]) {
            return false;
        }

        if (! $dispatched->delay instanceof DateTimeInterface) {
            return false;
        }

        return $dispatched->delay->getTimestamp() === $expectedDelay->getTimestamp()
            && $dispatched->syncRunId === 77;
    });

    expect($dispatchLockService->released)->toBe([]);
});

test('it releases the lock when translation fails', function () {
    $translationKey = TranslationKey::factory()->create();

    expectAutotranslateLock($translationKey, language_token('fr'));
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $job = new BatchTranslateTranslationKeysJob([
        $translationKey->id,
    ], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service
        ->shouldReceive('translateFromLanguage')
        ->once()
        ->andThrow(new RuntimeException('Boom'));

    $job->handle($service, new TranslationValueRepository);

    $this->assertDatabaseMissing('translation_values', [
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('fr'),
    ]);
});

test('it completes the sync run and dispatches automatic pull request job when the final batch finishes', function () {
    Queue::fake();

    $translationKey = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $translationKey->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
        'changed_keys_count' => 1,
        'queued_batches_count' => 1,
        'automatic_pr_creation' => AutomaticPrCreationMode::MergeMainBranch->value,
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'pr_output_transformer' => 'function getPullRequestFiles() { return []; }',
    ]);

    expectAutotranslateLock($translationKey, language_token('fr'));
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $job = new BatchTranslateTranslationKeysJob(
        [$translationKey->id],
        language_token('fr'),
        language_token('en'),
        120,
        syncRunId: $run->id,
    );

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('forgetOutput');
    $service
        ->shouldReceive('translateFromLanguage')
        ->once()
        ->andReturn([
            'translated_value' => 'Bonjour',
            'terms' => [],
            'examples' => [],
        ]);

    $job->handle($service, new TranslationValueRepository, translationSyncRunService: app(TranslationSyncRunService::class));

    $run->refresh();

    expect($run->status)->toBe(TranslationSyncRunStatus::Completed->value)
        ->and($run->pending_batch_jobs)->toBe(0);

    Queue::assertPushed(CreateAutomaticTranslationPullRequestJob::class, function (CreateAutomaticTranslationPullRequestJob $dispatched) use ($run): bool {
        return $dispatched->translationSyncRunId === $run->id;
    });
});

test('it waits for updated source translations before opening the automatic pull request', function (): void {
    Queue::fake();

    $key = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $key->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
        'changed_keys_count' => 1,
        'automatic_pr_creation' => AutomaticPrCreationMode::MergeMainBranch->value,
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'pr_output_transformer' => 'function getPullRequestFiles() { return []; }',
    ]);
    $sourceLanguage = language_token('en');
    $targetLanguage = language_token('fr');
    TranslationValue::factory()->for($key)->forLanguage($sourceLanguage)->version(1)->create([
        'translation_value' => 'Original',
    ]);
    $dispatchLocks = Mockery::mock(TranslationDispatchLockService::class);
    $dispatchLocks->shouldReceive('release')->zeroOrMoreTimes();
    $dispatchLocks->shouldReceive('renew')->zeroOrMoreTimes();
    $dispatchLocks->shouldNotReceive('reserve');
    $translator = Mockery::mock(AiTranslationService::class);
    $translator->shouldReceive('keptOutput')->andReturnNull();
    $translator->shouldReceive('wasPaid')->andReturnFalse();
    $translator->shouldReceive('bindOutput');
    $translator->shouldReceive('forgetOutput');
    $translator->shouldReceive('translateFromLanguage')->once()->andReturnUsing(function () use ($key, $sourceLanguage): array {
        TranslationValue::factory()->for($key)->forLanguage($sourceLanguage)->version(2)->create([
            'translation_value' => 'Updated',
        ]);

        return ['translated_value' => 'Ancien'];
    });

    expectAutotranslateLock($key, $targetLanguage);
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();
    $values = app(TranslationValueRepository::class);
    (new BatchTranslateTranslationKeysJob([$key->id], $targetLanguage, $sourceLanguage, syncRunId: $run->id))
        ->handle($translator, $values, translationDispatchLockService: $dispatchLocks);

    expect($run->refresh()->status)->toBe(TranslationSyncRunStatus::Processing->value)
        ->and($run->pending_batch_jobs)->toBe(1);
    Queue::assertNotPushed(CreateAutomaticTranslationPullRequestJob::class);
    $continuation = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    expect($continuation->syncRunId)->toBe($run->id)
        ->and($continuation->translationKeyIds)->toBe([$key->id]);

    expectAutotranslateLock($key, $targetLanguage);
    $translator->shouldReceive('translateFromLanguage')->once()->andReturnUsing(function (TranslationKey $translationKey) use ($values, $sourceLanguage): array {
        expect($values->getLatestValuesForKey($translationKey)->get($sourceLanguage)->translation_value)->toBe('Updated');

        return ['translated_value' => 'Nouveau'];
    });
    $continuation->handle($translator, $values, translationDispatchLockService: $dispatchLocks);

    expect($values->getLatestValuesForKey($key)->get($targetLanguage)->translation_value)->toBe('Nouveau')
        ->and($run->refresh()->status)->toBe(TranslationSyncRunStatus::Completed->value)
        ->and($run->pending_batch_jobs)->toBe(0);
    Queue::assertPushed(CreateAutomaticTranslationPullRequestJob::class, 1);
});

test('it retries failed sync keys without completing the sync run', function () {
    Queue::fake();

    $translationKey = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $translationKey->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    expectAutotranslateLock($translationKey, language_token('fr'));
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    $job = new class([$translationKey->id], language_token('fr'), language_token('en'), 45, syncRunId: $run->id) extends BatchTranslateTranslationKeysJob
    {
        protected function retryDelaySeconds(): int
        {
            return 0;
        }
    };

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('bindOutput');
    $service
        ->shouldReceive('translateFromLanguage')
        ->once()
        ->andThrow(new RuntimeException('AI unavailable'));

    $job->handle($service, new TranslationValueRepository, translationSyncRunService: app(TranslationSyncRunService::class));

    $run->refresh();

    expect($run->status)->toBe(TranslationSyncRunStatus::Processing->value)
        ->and($run->pending_batch_jobs)->toBe(1);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($translationKey, $run): bool {
        return $dispatched->translationKeyIds === [$translationKey->id]
            && $dispatched->syncRunId === $run->id
            && $dispatched->syncRetryCount === 1;
    });
    Queue::assertNotPushed(CreateAutomaticTranslationPullRequestJob::class);
});

test('it retries sync keys when their translation lock is held', function () {
    Queue::fake();

    $translationKey = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $translationKey->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    expectAutotranslateLock($translationKey, language_token('fr'), false);
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    $job = new BatchTranslateTranslationKeysJob(
        [$translationKey->id],
        language_token('fr'),
        language_token('en'),
        45,
        syncRunId: $run->id,
    );

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldNotReceive('translateFromLanguage');

    $job->handle($service, new TranslationValueRepository, translationSyncRunService: app(TranslationSyncRunService::class));

    $run->refresh();

    expect($run->status)->toBe(TranslationSyncRunStatus::Processing->value)
        ->and($run->pending_batch_jobs)->toBe(1);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($translationKey): bool {
        return $dispatched->translationKeyIds === [$translationKey->id]
            && $dispatched->syncRetryCount === 1;
    });
    Queue::assertNotPushed(CreateAutomaticTranslationPullRequestJob::class);
});

test('it fails the sync run instead of creating a pull request after retries are exhausted', function () {
    Queue::fake();

    $translationKey = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $translationKey->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    expectAutotranslateLock($translationKey, language_token('fr'), false);
    Redis::shouldReceive('command')
        ->with('set', Mockery::on(fn (array $args): bool => str_contains((string) ($args[0] ?? ''), ':dispatch-lock:')))
        ->zeroOrMoreTimes()
        ->andReturnTrue();

    $job = new BatchTranslateTranslationKeysJob(
        [$translationKey->id],
        language_token('fr'),
        language_token('en'),
        45,
        syncRunId: $run->id,
        syncRetryCount: 3,
    );

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldNotReceive('translateFromLanguage');

    $job->handle($service, new TranslationValueRepository, translationSyncRunService: app(TranslationSyncRunService::class));

    $run->refresh();

    expect($run->status)->toBe(TranslationSyncRunStatus::Failed->value)
        ->and($run->pending_batch_jobs)->toBe(0)
        ->and($run->failure_reason)->toContain('after 4 attempts');

    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
    Queue::assertNotPushed(CreateAutomaticTranslationPullRequestJob::class);
});

test('a provider error does not reveal the hosted model in the sync run failure', function () {
    Queue::fake();

    $translationKey = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $translationKey->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    expectAutotranslateLock($translationKey, language_token('fr'));
    Redis::shouldReceive('command')->zeroOrMoreTimes()->andReturnTrue();

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('translateFromLanguage')->once()
        ->andThrow(new RuntimeException('OpenAI Error [404]: The model `hosted-secret-model` does not exist'));

    (new BatchTranslateTranslationKeysJob([$translationKey->id], language_token('fr'), language_token('en'), 45, syncRunId: $run->id, syncRetryCount: 3))
        ->handle($service, new TranslationValueRepository, translationSyncRunService: app(TranslationSyncRunService::class));

    expect($run->refresh()->failure_reason)
        ->toContain('The AI request failed.')
        ->not->toContain('hosted-secret-model')
        ->not->toContain('OpenAI');
});

test('it marks the sync run as failed when the queued job fails', function () {
    $run = TranslationSyncRun::factory()->create([
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    $job = new BatchTranslateTranslationKeysJob([123], language_token('fr'), language_token('en'), 120, syncRunId: $run->id);
    $job->failed(new RuntimeException('OpenAI Error [404]: The model `hosted-secret-model` does not exist'));

    $run->refresh();

    expect($run->status)->toBe(TranslationSyncRunStatus::Failed->value)
        ->and($run->failure_reason)->toBe('Translation batch failed.');
});

test('a stale batch failure cannot overwrite a completed sync run', function () {
    $run = TranslationSyncRun::factory()->create([
        'status' => TranslationSyncRunStatus::Completed->value,
        'pending_batch_jobs' => 0,
    ]);

    $job = new BatchTranslateTranslationKeysJob([123], language_token('fr'), language_token('en'), 45, syncRunId: $run->id);
    $job->failed(new RuntimeException('Late queue failure'));

    $run->refresh();

    expect($run->status)->toBe(TranslationSyncRunStatus::Completed->value)
        ->and($run->failure_reason)->toBeNull();
});

test('translation status tolerates unavailable locks and cache reads', function () {
    Log::shouldReceive('warning')->times(3);
    Cache::shouldReceive('lock')->twice()->andThrow(new RuntimeException('Lock unavailable'));
    Cache::shouldReceive('many')->once()->andThrow(new RuntimeException('Cache unavailable'));

    $tracker = app(ActiveTranslationTracker::class);
    $tracker->start(1, 'fr', 'batch');
    $tracker->finish(1, 'fr', 'batch');
    expect($tracker->activeLanguages([1 => ['fr']]))->toBe([]);
});

test('a source upload during translation or dispatch release schedules the latest source', function (bool $updateOnRelease): void {
    Queue::fake();
    $key = TranslationKey::factory()->create();
    expectAutotranslateLock($key, language_token('fr'));
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id, 'language_code' => language_token('en'),
        'translation_value' => 'Original', 'version' => 1,
    ]);
    $updateSource = function () use ($key): void {
        TranslationValue::factory()->create([
            'translation_key_id' => $key->id, 'language_code' => language_token('en'),
            'translation_value' => 'Updated', 'version' => 2,
        ]);
    };
    $dispatchLocks = Mockery::mock(TranslationDispatchLockService::class);
    $dispatchLocks->shouldReceive('release')->once()->with($key->id, language_token('fr'))
        ->andReturnUsing(function () use ($updateOnRelease, $updateSource): void {
            if ($updateOnRelease) {
                $updateSource();
            }
        });
    $dispatchLocks->shouldReceive('reserve')->once()->with($key->id, language_token('fr'))->andReturnTrue();
    $translator = Mockery::mock(AiTranslationService::class);
    $translator->shouldReceive('forgetOutput');
    $translator->shouldReceive('bindOutput');
    $translator->shouldReceive('keptOutput')->andReturnNull();
    $translator->shouldReceive('wasPaid')->andReturnFalse();
    $translator->shouldReceive('translateFromLanguage')->once()->andReturnUsing(function () use ($updateOnRelease, $updateSource): array {
        if (! $updateOnRelease) {
            $updateSource();
        }

        return ['translated_value' => 'Ancien'];
    });

    (new BatchTranslateTranslationKeysJob([$key->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard))
        ->handle($translator, new TranslationValueRepository, translationDispatchLockService: $dispatchLocks);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job): bool => $job->translationKeyIds === [$key->id] && $job->targetLanguage === language_token('fr'));
    expect(app(TranslationValueRepository::class)->getLatestValuesForKey($key)->get(language_token('en'))->translation_value)->toBe('Updated');
})->with([false, true]);

test('translation timeouts leave time for worker termination before queue retries', function (): void {
    $job = new BatchTranslateTranslationKeysJob([], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);
    $syncJob = new BatchTranslateTranslationKeysJob([], language_token('fr'), language_token('en'), syncRunId: 42);
    expect($job->timeout)->toBe(300)->and($job->tries)->toBe(0)->and($job->failOnTimeout)->toBeFalse()
        ->and($syncJob->timeout)->toBe(55)->and($syncJob->tries)->toBe(1)->and($syncJob->failOnTimeout)->toBeTrue();
    $supervisorTimeout = config('horizon.defaults.supervisor-1.timeout');
    expect($supervisorTimeout)->toBeGreaterThan($job->timeout);
    foreach (['redis', 'database', 'beanstalkd'] as $connection) {
        expect(config("queue.connections.{$connection}.retry_after"))->toBeGreaterThan($supervisorTimeout);
    }
});

test('database locks deduplicate dispatch and processing independently without Redis', function () {
    config()->set('ai_translation.database_locks', true);
    $key = TranslationKey::factory()->create();
    $language = language_token('fr');
    $locks = app(TranslationDispatchLockService::class);

    expect($locks->reserve($key->id, $language, 10))->toBeTrue();
    $locks->renew($key->id, $language);
    $this->travel(15)->seconds();
    expect($locks->reserve($key->id, $language))->toBeFalse()
        ->and($key->acquireAutotranslateLock($language))->toBeTrue()
        ->and($key->acquireAutotranslateLock($language))->toBeFalse();

    $locks->release($key->id, $language);
    $key->releaseAutotranslateLock($language);
    expect($locks->reserve($key->id, $language))->toBeTrue()
        ->and($key->acquireAutotranslateLock($language))->toBeTrue();
});

test('sync run fails when a batch key is already awaiting QA repair', function () {
    Queue::fake();

    $key = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $key->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    $repairs = Mockery::mock(TranslationRepairService::class);
    $repairs->shouldReceive('pendingKeyIds')
        ->once()
        ->with([$key->id], language_token('fr'))
        ->andReturn([$key->id]);
    app()->instance(TranslationRepairService::class, $repairs);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldNotReceive('translateFromLanguage');

    $job = new BatchTranslateTranslationKeysJob([$key->id], language_token('fr'), language_token('en'), 45, syncRunId: $run->id);
    $job->handle($service, new TranslationValueRepository);

    $run->refresh();
    expect($run->status)->toBe(TranslationSyncRunStatus::Failed->value)
        ->and($run->failure_reason)->toContain('QA repair');
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
});

test('sync run retries source-changed keys with a fresh spend key prefix', function () {
    Queue::fake();
    config()->set('ai_translation.database_locks', true);

    $key = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $key->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Original',
        'version' => 1,
    ]);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('translateFromLanguage')
        ->once()
        ->andReturnUsing(function () use ($key): array {
            TranslationValue::factory()->create([
                'translation_key_id' => $key->id,
                'language_code' => language_token('en'),
                'translation_value' => 'Updated while translating',
                'version' => 2,
            ]);

            return ['translated_value' => 'Ancien'];
        });

    $job = new BatchTranslateTranslationKeysJob(
        [$key->id],
        language_token('fr'),
        language_token('en'),
        45,
        spendKeyPrefix: 'original-prefix',
        syncRunId: $run->id,
    );
    $job->handle($service, new TranslationValueRepository);

    $run->refresh();
    expect($run->status)->toBe(TranslationSyncRunStatus::Processing->value)
        ->and($run->pending_batch_jobs)->toBe(1);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $pushed) use ($key, $run): bool {
        $reflection = new ReflectionProperty(BatchTranslateTranslationKeysJob::class, 'spendKeyPrefix');

        return $pushed->translationKeyIds === [$key->id]
            && $pushed->syncRunId === $run->id
            && $pushed->syncRetryCount === 1
            && $reflection->getValue($pushed) !== 'original-prefix';
    });
});

test('sync run fails immediately on terminal failure even when the time limit is reached', function () {
    Queue::fake();
    config()->set('ai_translation.database_locks', true);

    $firstKey = TranslationKey::factory()->create();
    $secondKey = TranslationKey::factory()->create(['project_id' => $firstKey->project_id]);
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $firstKey->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    foreach ([$firstKey, $secondKey] as $key) {
        TranslationValue::factory()->create([
            'translation_key_id' => $key->id,
            'language_code' => language_token('en'),
            'translation_value' => 'Hello',
            'version' => 1,
        ]);
    }

    $job = new class([$firstKey->id, $secondKey->id], language_token('fr'), language_token('en'), 1, AiProcessingMode::Standard, syncRunId: $run->id) extends BatchTranslateTranslationKeysJob
    {
        /** @var list<float> */
        public array $times = [];

        protected function now(): float
        {
            return array_shift($this->times) ?? 0.0;
        }
    };
    $job->times = [0.0, 0.0, 2.0];

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('translateFromLanguage')
        ->once()
        ->andThrow(new AiOutputTruncatedException($firstKey->id, language_token('fr')));

    $job->handle($service, new TranslationValueRepository);

    $run->refresh();
    expect($run->status)->toBe(TranslationSyncRunStatus::Failed->value)
        ->and($run->failure_reason)->toContain('truncated');
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
});

test('sync run increments pending batch jobs when a batch splits into follow-up and retry continuations', function () {
    Queue::fake();
    config()->set('ai_translation.database_locks', true);

    $firstKey = TranslationKey::factory()->create();
    $secondKey = TranslationKey::factory()->create(['project_id' => $firstKey->project_id]);
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $firstKey->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    foreach ([$firstKey, $secondKey] as $key) {
        TranslationValue::factory()->create([
            'translation_key_id' => $key->id,
            'language_code' => language_token('en'),
            'translation_value' => 'Hello',
            'version' => 1,
        ]);
    }

    $job = new class([$firstKey->id, $secondKey->id], language_token('fr'), language_token('en'), 1, AiProcessingMode::Standard, syncRunId: $run->id) extends BatchTranslateTranslationKeysJob
    {
        /** @var list<float> */
        public array $times = [];

        protected function now(): float
        {
            return array_shift($this->times) ?? 0.0;
        }
    };
    $job->times = [0.0, 0.0, 2.0];

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('translateFromLanguage')
        ->once()
        ->andThrow(new RuntimeException('Transient provider error'));

    $job->handle($service, new TranslationValueRepository);

    $run->refresh();
    expect($run->status)->toBe(TranslationSyncRunStatus::Processing->value)
        ->and($run->pending_batch_jobs)->toBe(2);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 2);
});

test('sync run paid-output recovery retries locked keys with the same spend key prefix', function () {
    Queue::fake();
    config()->set('ai_translation.database_locks', true);

    $key = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $key->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    $source = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    // Hold the autotranslate lock so paid-output recovery hits 'locked'.
    expect($key->acquireAutotranslateLock(language_token('fr')))->toBeTrue();

    $kept = new AiTranslationOutput([
        'spend_key' => "standard:kept-prefix:{$key->id}",
        'response' => json_encode(['translated_value' => 'Bonjour'], JSON_THROW_ON_ERROR),
        'target_version' => 0,
        'source_value_id' => $source->id,
        'source_context_hash' => hash('sha256', ''),
        'answered_question_id' => null,
    ]);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('keptOutput')->once()->andReturn($kept);
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldNotReceive('translateFromLanguage');

    $job = new BatchTranslateTranslationKeysJob(
        [$key->id],
        language_token('fr'),
        language_token('en'),
        45,
        spendKeyPrefix: 'kept-prefix',
        syncRunId: $run->id,
    );
    $job->handle($service, new TranslationValueRepository);

    $key->releaseAutotranslateLock(language_token('fr'));
    $run->refresh();

    expect($run->status)->toBe(TranslationSyncRunStatus::Processing->value)
        ->and($run->pending_batch_jobs)->toBe(1);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $pushed) use ($key, $run): bool {
        $reflection = new ReflectionProperty(BatchTranslateTranslationKeysJob::class, 'spendKeyPrefix');

        return $pushed->translationKeyIds === [$key->id]
            && $pushed->syncRunId === $run->id
            && $pushed->syncRetryCount === 1
            && $reflection->getValue($pushed) === 'kept-prefix';
    });
});

test('sync run paid-output recovery fails the sync run when deferred for QA repair', function () {
    Queue::fake();
    config()->set('ai_translation.database_locks', true);

    $key = TranslationKey::factory()->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $key->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    $source = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello :name',
        'version' => 1,
    ]);

    $kept = new AiTranslationOutput([
        'spend_key' => "standard:kept-repair-prefix:{$key->id}",
        'response' => json_encode(['translated_value' => 'Bonjour'], JSON_THROW_ON_ERROR),
        'target_version' => 0,
        'source_value_id' => $source->id,
        'source_context_hash' => hash('sha256', ''),
        'answered_question_id' => null,
    ]);

    $repair = new TranslationRepair;
    $repairs = Mockery::mock(TranslationRepairService::class);
    $repairs->shouldReceive('pendingKeyIds')->once()->andReturn([]);
    $repairs->shouldReceive('defer')->once()->andReturn($repair);
    $repairs->shouldReceive('start')->once()->with([$repair]);
    app()->instance(TranslationRepairService::class, $repairs);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('keptOutput')->once()->andReturn($kept);
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldNotReceive('translateFromLanguage');

    $job = new BatchTranslateTranslationKeysJob(
        [$key->id],
        language_token('fr'),
        language_token('en'),
        45,
        spendKeyPrefix: 'kept-repair-prefix',
        syncRunId: $run->id,
    );
    $job->handle($service, new TranslationValueRepository);

    $run->refresh();
    expect($run->status)->toBe(TranslationSyncRunStatus::Failed->value)
        ->and($run->failure_reason)->toContain('QA repair');
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
});

test('sync run paid-output recovery keeps source-changed retries inside the sync run', function () {
    Queue::fake();
    config()->set('ai_translation.database_locks', true);

    $key = TranslationKey::factory()->create(['context' => 'Updated context']);
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $key->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    $source = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    $kept = new AiTranslationOutput([
        'spend_key' => "standard:kept-source-prefix:{$key->id}",
        'response' => json_encode(['translated_value' => 'Bonjour'], JSON_THROW_ON_ERROR),
        'target_version' => 0,
        'source_value_id' => $source->id,
        'source_context_hash' => hash('sha256', 'Old context'),
        'answered_question_id' => null,
    ]);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('keptOutput')->once()->andReturn($kept);
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('forgetOutput')->once()->with("standard:kept-source-prefix:{$key->id}");
    $service->shouldNotReceive('translateFromLanguage');

    $job = new BatchTranslateTranslationKeysJob(
        [$key->id],
        language_token('fr'),
        language_token('en'),
        45,
        spendKeyPrefix: 'kept-source-prefix',
        syncRunId: $run->id,
    );
    $job->handle($service, new TranslationValueRepository);

    $run->refresh();
    expect($run->status)->toBe(TranslationSyncRunStatus::Processing->value)
        ->and($run->pending_batch_jobs)->toBe(1);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $pushed) use ($key, $run): bool {
        $prefixProp = new ReflectionProperty(BatchTranslateTranslationKeysJob::class, 'spendKeyPrefix');
        $forceProp = new ReflectionProperty(BatchTranslateTranslationKeysJob::class, 'forceRetranslate');

        return $pushed->translationKeyIds === [$key->id]
            && $pushed->syncRunId === $run->id
            && $pushed->syncRetryCount === 1
            && $prefixProp->getValue($pushed) !== 'kept-source-prefix'
            && $forceProp->getValue($pushed) === true;
    });
});

test('sync run context-only retry retranslates even when source value id is unchanged', function () {
    Queue::fake();
    config()->set('ai_translation.database_locks', true);

    $key = TranslationKey::factory()->create(['context' => 'New context']);
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $key->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    $source = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('fr'),
        'translation_value' => 'Ancien Bonjour',
        'source_value_id' => $source->id,
        'version' => 1,
        'is_ai_translation' => true,
    ]);

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldReceive('translateFromLanguage')
        ->once()
        ->andReturn(['translated_value' => 'Nouveau Bonjour']);

    $job = new BatchTranslateTranslationKeysJob(
        [$key->id],
        language_token('fr'),
        language_token('en'),
        45,
        syncRunId: $run->id,
        syncRetryCount: 1,
        forceRetranslate: true,
    );
    $job->handle($service, new TranslationValueRepository);

    $this->assertDatabaseHas('translation_values', [
        'translation_key_id' => $key->id,
        'language_code' => language_token('fr'),
        'translation_value' => 'Nouveau Bonjour',
        'version' => 2,
    ]);
});

test('sync run context-only retry preserves forceRetranslate across subsequent retry continuations', function () {
    Queue::fake();
    config()->set('ai_translation.database_locks', true);

    $key = TranslationKey::factory()->create(['context' => 'New context']);
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $key->project_id,
        'status' => TranslationSyncRunStatus::Processing->value,
        'pending_batch_jobs' => 1,
    ]);

    $source = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('fr'),
        'translation_value' => 'Ancien Bonjour',
        'source_value_id' => $source->id,
        'version' => 1,
        'is_ai_translation' => true,
    ]);

    // Hold lock so the forced retry must schedule another retry continuation.
    expect($key->acquireAutotranslateLock(language_token('fr')))->toBeTrue();

    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('wasPaid')->andReturnFalse();
    $service->shouldNotReceive('translateFromLanguage');

    $job = new BatchTranslateTranslationKeysJob(
        [$key->id],
        language_token('fr'),
        language_token('en'),
        45,
        syncRunId: $run->id,
        syncRetryCount: 1,
        forceRetranslate: true,
    );
    $job->handle($service, new TranslationValueRepository);

    $key->releaseAutotranslateLock(language_token('fr'));

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $pushed) use ($key, $run): bool {
        $forceProp = new ReflectionProperty(BatchTranslateTranslationKeysJob::class, 'forceRetranslate');

        return $pushed->translationKeyIds === [$key->id]
            && $pushed->syncRunId === $run->id
            && $pushed->syncRetryCount === 2
            && $forceProp->getValue($pushed) === true;
    });
});
