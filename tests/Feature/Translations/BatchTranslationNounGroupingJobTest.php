<?php

use App\Models\Project;
use App\Modules\Translations\Jobs\BatchTranslationNounGroupingJob;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\NounExtractionService;
use App\Modules\Translations\Services\TranslationBatchingService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

afterEach(function (): void {
    \Mockery::close();
});

test('it batches translation keys that share nouns', function () {
    Bus::fake();

    $project = Project::factory()->create();

    $firstKey = TranslationKey::factory()->create(['project_id' => $project->id]);
    $secondKey = TranslationKey::factory()->create(['project_id' => $project->id]);
    $thirdKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    TranslationValue::factory()->create([
        'translation_key_id' => $firstKey->id,
        'language_code' => 'en',
        'translation_value' => 'Blue car',
        'version' => 0,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $secondKey->id,
        'language_code' => 'en',
        'translation_value' => 'Red car',
        'version' => 0,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $thirdKey->id,
        'language_code' => 'en',
        'translation_value' => 'Green house',
        'version' => 0,
    ]);

    $job = new BatchTranslationNounGroupingJob([
        $firstKey->id,
        $secondKey->id,
        $thirdKey->id,
    ], 'fr', 'en');

    $job->handle(app(TranslationBatchingService::class));

    Bus::assertDispatchedTimes(BatchTranslateTranslationKeysJob::class, 2);

    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($firstKey, $secondKey): bool {
        $ids = $dispatched->translationKeyIds;
        sort($ids);

        return $ids === [$firstKey->id, $secondKey->id]
            && $dispatched->targetLanguage === 'fr'
            && $dispatched->defaultLanguage === 'en';
    });

    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($thirdKey): bool {
        return $dispatched->translationKeyIds === [$thirdKey->id]
            && $dispatched->targetLanguage === 'fr'
            && $dispatched->defaultLanguage === 'en';
    });
});

test('it skips keys missing default translations', function () {
    Bus::fake();

    $project = Project::factory()->create();

    $withDefault = TranslationKey::factory()->create(['project_id' => $project->id]);
    $missingDefault = TranslationKey::factory()->create(['project_id' => $project->id]);

    TranslationValue::factory()->create([
        'translation_key_id' => $withDefault->id,
        'language_code' => 'en',
        'translation_value' => 'Blue car',
        'version' => 0,
    ]);

    $job = new BatchTranslationNounGroupingJob([
        $withDefault->id,
        $missingDefault->id,
    ], 'fr', 'en');

    $job->handle(app(TranslationBatchingService::class));

    Bus::assertDispatchedTimes(BatchTranslateTranslationKeysJob::class, 1);

    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($withDefault): bool {
        return $dispatched->translationKeyIds === [$withDefault->id]
            && $dispatched->targetLanguage === 'fr'
            && $dispatched->defaultLanguage === 'en';
    });
});

test('it dispatches only batches that can acquire dispatch locks', function () {
    Bus::fake();

    $project = Project::factory()->create();

    $firstKey = TranslationKey::factory()->create(['project_id' => $project->id]);
    $secondKey = TranslationKey::factory()->create(['project_id' => $project->id]);
    $thirdKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    TranslationValue::factory()->create([
        'translation_key_id' => $firstKey->id,
        'language_code' => 'en',
        'translation_value' => 'Blue car',
        'version' => 0,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $secondKey->id,
        'language_code' => 'en',
        'translation_value' => 'Red car',
        'version' => 0,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $thirdKey->id,
        'language_code' => 'en',
        'translation_value' => 'Green house',
        'version' => 0,
    ]);

    $nounExtractor = \Mockery::mock(NounExtractionService::class);
    $nounExtractor
        ->shouldReceive('extract')
        ->andReturnUsing(function (string $text): array {
            return match ($text) {
                'Blue car' => ['car'],
                'Red car' => ['car'],
                'Green house' => ['house'],
                default => [],
            };
        });

    app()->instance(NounExtractionService::class, $nounExtractor);

    $blockedIds = [$firstKey->id, $secondKey->id];
    sort($blockedIds);

    $dispatchLockService = new class($blockedIds) extends TranslationDispatchLockService {
        /** @param list<int> $blockedIds */
        public function __construct(private array $blockedIds)
        {
        }

        public function reserveMany(array $translationKeyIds, string $targetLanguage, ?int $ttlSeconds = null): array
        {
            $ids = $translationKeyIds;
            sort($ids);

            if ($ids === $this->blockedIds) {
                return [];
            }

            return $translationKeyIds;
        }
    };

    $job = new BatchTranslationNounGroupingJob([
        $firstKey->id,
        $secondKey->id,
        $thirdKey->id,
    ], 'fr', 'en');

    $job->handle(app(TranslationBatchingService::class), $dispatchLockService);

    Bus::assertDispatchedTimes(BatchTranslateTranslationKeysJob::class, 1);
    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($thirdKey): bool {
        return $dispatched->translationKeyIds === [$thirdKey->id]
            && $dispatched->targetLanguage === 'fr'
            && $dispatched->defaultLanguage === 'en';
    });
});
