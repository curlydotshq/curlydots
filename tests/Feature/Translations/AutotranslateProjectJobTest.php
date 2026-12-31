<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\ActiveTranslationTracker;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function createProjectSettings(Project $project, string $defaultLanguage = 'en', array $translatedLanguages = ['de', 'fr']): void
{
    $defaultLanguageToken = language_token($defaultLanguage);
    $translatedLanguageTokens = array_values(array_map(
        static fn (string $language): string => str_starts_with(trim($language), '{') ? $language : language_token($language),
        $translatedLanguages,
    ));

    ProjectSetting::factory()->for($project)->setting('default_language', $defaultLanguageToken)->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode($translatedLanguageTokens, JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', '')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', '')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
}

test('it dispatches BatchTranslateTranslationKeysJob for each missing target language', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectSettings($project, 'en', ['de', 'fr']);

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => 'en',
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    $job = new AutotranslateProjectJob($project->id);
    $job->handle(app(ProjectSettingsService::class));

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 2);
    $targets = [$project->id => [language_token('de'), language_token('fr')]];
    $tracker = app(ActiveTranslationTracker::class);
    expect($tracker->activeLanguages($targets))->toBe([$project->id => array_fill_keys($targets[$project->id], true)]);

    foreach (Queue::pushed(BatchTranslateTranslationKeysJob::class) as $batch) {
        $batch->failed(new RuntimeException('Worker failed'));
    }
    expect($tracker->activeLanguages($targets))->toBe([]);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($translationKey): bool {
        return $dispatched->translationKeyIds === [$translationKey->id]
            && $dispatched->targetLanguage === language_token('de')
            && $dispatched->defaultLanguage === language_token('en');
    });

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($translationKey): bool {
        return $dispatched->translationKeyIds === [$translationKey->id]
            && $dispatched->targetLanguage === language_token('fr')
            && $dispatched->defaultLanguage === language_token('en');
    });
});

test('it includes recent keys only for requested configured targets when enabled', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectSettings($project, 'en', ['de', 'fr']);
    $key = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(5),
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => 'en',
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    $job = new AutotranslateProjectJob(
        projectId: $project->id,
        onlyLanguages: [language_token('fr'), language_token('es')],
        includeRecentKeys: true,
    );
    $job->handle(app(ProjectSettingsService::class));

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $batch): bool => $batch->targetLanguage === language_token('fr') && $batch->translationKeyIds === [$key->id]
    );
});

test('it groups key IDs by missing language correctly', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectSettings($project, 'en', ['de', 'fr']);

    $keyA = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    $keyB = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    $keyC = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    // keyA has en only → missing de, fr
    TranslationValue::factory()->create([
        'translation_key_id' => $keyA->id,
        'language_code' => 'en',
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    // keyB has en and de → missing fr only
    TranslationValue::factory()->create([
        'translation_key_id' => $keyB->id,
        'language_code' => 'en',
        'translation_value' => 'World',
        'version' => 1,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $keyB->id,
        'language_code' => 'de',
        'translation_value' => 'Welt',
        'version' => 1,
    ]);

    // keyC has en only → missing de, fr
    TranslationValue::factory()->create([
        'translation_key_id' => $keyC->id,
        'language_code' => 'en',
        'translation_value' => 'Goodbye',
        'version' => 1,
    ]);

    $job = new AutotranslateProjectJob($project->id);
    $job->handle(app(ProjectSettingsService::class));

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 2);

    // "de" batch should contain keyA and keyC (keyB already has "de")
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($keyA, $keyC): bool {
        if ($dispatched->targetLanguage !== language_token('de')) {
            return false;
        }

        $ids = $dispatched->translationKeyIds;
        sort($ids);
        $expected = [$keyA->id, $keyC->id];
        sort($expected);

        return $ids === $expected && $dispatched->defaultLanguage === language_token('en');
    });

    // "fr" batch should contain keyA, keyB, and keyC
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($keyA, $keyB, $keyC): bool {
        if ($dispatched->targetLanguage !== language_token('fr')) {
            return false;
        }

        $ids = $dispatched->translationKeyIds;
        sort($ids);
        $expected = [$keyA->id, $keyB->id, $keyC->id];
        sort($expected);

        return $ids === $expected && $dispatched->defaultLanguage === language_token('en');
    });
});

test('it skips keys that have no default language value', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectSettings($project, 'en', ['de']);

    $keyWithDefault = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    $keyWithoutDefault = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $keyWithDefault->id,
        'language_code' => 'en',
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    // keyWithoutDefault has no translation values at all

    $job = new AutotranslateProjectJob($project->id);
    $job->handle(app(ProjectSettingsService::class));

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($keyWithDefault): bool {
        return $dispatched->translationKeyIds === [$keyWithDefault->id]
            && $dispatched->targetLanguage === language_token('de');
    });
});

test('it does not dispatch for the default language itself', function () {
    Queue::fake();

    $project = Project::factory()->create();
    // Default is "en", translated includes "en" and "de"
    createProjectSettings($project, 'en', ['en', 'de']);

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => 'en',
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    $job = new AutotranslateProjectJob($project->id);
    $job->handle(app(ProjectSettingsService::class));

    // Should only dispatch for "de", not "en"
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched): bool {
        return $dispatched->targetLanguage === language_token('de');
    });
});

test('it does not dispatch when all keys are already fully translated', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectSettings($project, 'en', ['de']);

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => 'en',
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => 'de',
        'translation_value' => 'Hallo',
        'version' => 1,
    ]);

    $job = new AutotranslateProjectJob($project->id);
    $job->handle(app(ProjectSettingsService::class));

    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
});

test('it only processes keys older than 30 minutes', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectSettings($project, 'en', ['de']);

    // Old key — should be processed
    $oldKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $oldKey->id,
        'language_code' => 'en',
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    // Recent key — should be skipped
    $recentKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(10),
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $recentKey->id,
        'language_code' => 'en',
        'translation_value' => 'World',
        'version' => 1,
    ]);

    $job = new AutotranslateProjectJob($project->id);
    $job->handle(app(ProjectSettingsService::class));

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $dispatched) use ($oldKey): bool {
        return $dispatched->translationKeyIds === [$oldKey->id];
    });
});

test('it deduplicates scans by project, language set and recent-key policy for one minute', function () {
    Queue::fake();
    AutotranslateProjectJob::dispatch(1, ['de', 'fr'], true);
    AutotranslateProjectJob::dispatch(1, ['fr', 'de'], true);
    Queue::assertPushed(AutotranslateProjectJob::class, 1);

    AutotranslateProjectJob::dispatch(2, ['de', 'fr'], true);
    AutotranslateProjectJob::dispatch(1, ['de'], true);
    AutotranslateProjectJob::dispatch(1, ['de', 'fr'], false);
    Queue::assertPushed(AutotranslateProjectJob::class, 4);

    $this->travel(61)->seconds();
    AutotranslateProjectJob::dispatch(1, ['de', 'fr'], true);
    Queue::assertPushed(AutotranslateProjectJob::class, 5);
});

test('it skips keys that are already dispatch-locked for a target language', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectSettings($project, 'en', ['de']);

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => 'en',
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    $dispatchLockService = new class extends TranslationDispatchLockService
    {
        /** @var list<array{ids: list<int>, language: string}> */
        public array $calls = [];

        public function reserveMany(array $translationKeyIds, string $targetLanguage, ?int $ttlSeconds = null): array
        {
            $this->calls[] = ['ids' => $translationKeyIds, 'language' => $targetLanguage];

            return [];
        }
    };

    $job = new AutotranslateProjectJob($project->id);
    $job->handle(
        app(ProjectSettingsService::class),
        $dispatchLockService,
    );

    expect($dispatchLockService->calls)->toHaveCount(1);
    expect($dispatchLockService->calls[0]['ids'])->toBe([$translationKey->id]);
    expect($dispatchLockService->calls[0]['language'])->toBe(language_token('de'));
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
});
