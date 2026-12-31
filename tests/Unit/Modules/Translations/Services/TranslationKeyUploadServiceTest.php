<?php

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\TranslationKeyUploadService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('it creates the initial source value through the repository using a normalized language token', function (): void {
    $project = Project::factory()->create();
    $languageTokenService = app(LanguageTokenService::class);
    $normalizedSourceLanguage = $languageTokenService->normalizeTokenOrLanguage('en');

    $translationValueRepository = \Mockery::mock(TranslationValueRepository::class);
    $translationValueRepository
        ->shouldReceive('createNextVersions')
        ->once()
        ->withArgs(function (TranslationKey $translationKey, array $translations, bool $isAiTranslation) use ($project, $normalizedSourceLanguage): bool {
            return $translationKey->project_id === $project->id
                && $translationKey->key === 'home.welcome'
                && $translations === [[
                    'language_code' => $normalizedSourceLanguage,
                    'expected_version' => 0,
                    'value' => 'Welcome',
                ]]
                && $isAiTranslation === false;
        });
    $translationValueRepository->shouldNotReceive('getLatestValuesForKey');

    $service = new TranslationKeyUploadService($translationValueRepository, $languageTokenService);

    $result = $service->storeTranslationKeys($project, [
        'entries' => [
            [
                'translationKey' => 'home.welcome',
                'sourceValue' => 'Welcome',
                'sourceLanguage' => 'en',
                'codeContext' => 'src/pages/Home.vue:12',
            ],
        ],
    ]);

    expect($result)->toBe([
        'accepted' => 1,
        'skipped' => 0,
        'duplicates' => 0,
        'dispatchable_key_ids' => [TranslationKey::query()->firstOrFail()->id],
        'first_source_key_ids' => [TranslationKey::query()->firstOrFail()->id],
    ]);
});

test('it rejects invalid source languages before persisting a translation key', function (): void {
    $project = Project::factory()->create();
    $languageTokenService = app(LanguageTokenService::class);

    $translationValueRepository = \Mockery::mock(TranslationValueRepository::class);
    $translationValueRepository->shouldNotReceive('createNextVersions');
    $translationValueRepository->shouldNotReceive('getLatestValuesForKey');

    $service = new TranslationKeyUploadService($translationValueRepository, $languageTokenService);

    expect(fn () => $service->storeTranslationKeys($project, [
        'entries' => [
            [
                'translationKey' => 'home.welcome',
                'sourceValue' => 'Welcome',
                'sourceLanguage' => '{"l":"en","f":"loud"}',
                'codeContext' => 'src/pages/Home.vue:12',
            ],
        ],
    ]))->toThrow(\InvalidArgumentException::class, 'Invalid formality value.');

    expect(TranslationKey::query()->count())->toBe(0);
});

test('it reloads the created key and source version after a concurrent insert collision', function (): void {
    $project = Project::factory()->create();
    $languageTokenService = app(LanguageTokenService::class);
    $normalizedSourceLanguage = $languageTokenService->normalizeTokenOrLanguage('en');

    $translationValueRepository = \Mockery::mock(TranslationValueRepository::class);
    $translationValueRepository
        ->shouldReceive('createSourceVersion')
        ->once()
        ->withArgs(function (TranslationKey $translationKey, array $translation) use ($project, $normalizedSourceLanguage): bool {
            return $translationKey->project_id === $project->id
                && $translationKey->key === 'home.concurrent'
                && $translation === [
                    'language_code' => $normalizedSourceLanguage,
                    'expected_version' => 1,
                    'value' => 'Welcome',
                ];
        });

    $service = new class($translationValueRepository, $languageTokenService) extends TranslationKeyUploadService
    {
        protected function createTranslationKeyWithInitialSourceValue(
            Project $project,
            string $translationKeyValue,
            ?string $formattedContext,
            string $normalizedSourceLanguage,
            string $sourceValue,
        ): TranslationKey {
            $translationKey = new TranslationKey;
            $translationKey->project_id = $project->id;
            $translationKey->key = $translationKeyValue;
            $translationKey->context = $formattedContext;
            $translationKey->save();
            TranslationValue::factory()->for($translationKey)->forLanguage($normalizedSourceLanguage)
                ->version(1)->create(['translation_value' => 'Hello']);

            throw new QueryException(
                'testing',
                'insert into "translation_keys"',
                [],
                new \Exception('SQLSTATE[23000]: duplicate entry for translation_keys_project_id_key_unique'),
            );
        }

        protected function isTranslationKeyCollision(QueryException $exception): bool
        {
            return true;
        }
    };

    $result = $service->storeTranslationKeys($project, [
        'entries' => [
            [
                'translationKey' => 'home.concurrent',
                'sourceValue' => 'Welcome',
                'sourceLanguage' => 'en',
                'codeContext' => 'src/pages/Home.vue:12',
            ],
        ],
    ]);

    expect($result['accepted'])->toBe(1);
    expect($result['skipped'])->toBe(0);
    expect($result['duplicates'])->toBe(0);
    expect($result['dispatchable_key_ids'])->toHaveCount(1);
    expect(TranslationKey::query()->where('project_id', $project->id)->where('key', 'home.concurrent')->count())->toBe(1);
});

test('unchanged uploads batch source reads instead of querying each key', function (int $keyCount): void {
    $project = Project::factory()->create();
    $keys = TranslationKey::factory()->count($keyCount)->create(['project_id' => $project->id]);
    foreach ($keys as $key) {
        \App\Modules\Translations\Models\TranslationValue::factory()->create([
            'translation_key_id' => $key->id, 'language_code' => language_token('en'),
            'translation_value' => 'Original', 'version' => 1,
        ]);
    }
    $connection = $project->getConnection();
    $connection->enableQueryLog();
    $connection->flushQueryLog();

    $result = app(TranslationKeyUploadService::class)->storeTranslationKeys($project, [
        'entries' => $keys->map(fn (TranslationKey $key): array => [
            'translationKey' => $key->key, 'sourceValue' => 'Original', 'sourceLanguage' => 'en',
        ])->all(),
    ]);

    $queries = $connection->getQueryLog();
    $connection->disableQueryLog();
    expect($result['skipped'])->toBe($keyCount)->and(count($queries))->toBeLessThanOrEqual(2 * (int) ceil($keyCount / 500));
    foreach ($queries as $query) {
        expect(count($query['bindings']))->toBeLessThanOrEqual(501);
    }
})->with([100, 1100]);
