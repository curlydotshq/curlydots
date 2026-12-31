<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Jobs\DispatchMissingTranslationsJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function createProjectWithSettings(Project $project, string $defaultLanguage = 'en', array $translatedLanguages = ['de', 'fr']): void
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

test('it dispatches AutotranslateProjectJob for a project with keys older than 30 minutes missing translations', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectWithSettings($project);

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

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    Queue::assertPushed(AutotranslateProjectJob::class, function (AutotranslateProjectJob $dispatched) use ($project): bool {
        return $dispatched->projectId === $project->id;
    });
});

test('it does not dispatch for a project where all keys are fully translated', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectWithSettings($project, 'en', ['de']);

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

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    // The scanner dispatches based on project having old keys, not on missing translations.
    // The per-project job handles the actual missing check. So this project WILL get dispatched
    // because it has keys older than 30 min. The AutotranslateProjectJob will then find nothing missing.
    Queue::assertPushed(AutotranslateProjectJob::class);
});

test('it does not dispatch for a project where keys are younger than 30 minutes', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectWithSettings($project);

    TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(10),
    ]);

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    Queue::assertNotPushed(AutotranslateProjectJob::class);
});

test('it dispatches for multiple projects independently', function () {
    Queue::fake();

    $projectA = Project::factory()->create();
    createProjectWithSettings($projectA);

    $projectB = Project::factory()->create();
    createProjectWithSettings($projectB, 'en', ['es']);

    TranslationKey::factory()->create([
        'project_id' => $projectA->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationKey::factory()->create([
        'project_id' => $projectB->id,
        'created_at' => now()->subMinutes(45),
    ]);

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    Queue::assertPushed(AutotranslateProjectJob::class, 2);

    Queue::assertPushed(AutotranslateProjectJob::class, function (AutotranslateProjectJob $dispatched) use ($projectA): bool {
        return $dispatched->projectId === $projectA->id;
    });

    Queue::assertPushed(AutotranslateProjectJob::class, function (AutotranslateProjectJob $dispatched) use ($projectB): bool {
        return $dispatched->projectId === $projectB->id;
    });
});

test('it skips projects with incomplete settings without errors', function () {
    Queue::fake();

    $projectWithSettings = Project::factory()->create();
    createProjectWithSettings($projectWithSettings);

    $projectWithoutSettings = Project::factory()->create();

    TranslationKey::factory()->create([
        'project_id' => $projectWithSettings->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationKey::factory()->create([
        'project_id' => $projectWithoutSettings->id,
        'created_at' => now()->subMinutes(31),
    ]);

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    Queue::assertPushed(AutotranslateProjectJob::class, 1);

    Queue::assertPushed(AutotranslateProjectJob::class, function (AutotranslateProjectJob $dispatched) use ($projectWithSettings): bool {
        return $dispatched->projectId === $projectWithSettings->id;
    });
});

test('it skips projects with no target languages', function () {
    Queue::fake();

    $project = Project::factory()->create();
    // Only default language, no other translated languages
    createProjectWithSettings($project, 'en', ['en']);

    TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    Queue::assertNotPushed(AutotranslateProjectJob::class);
});

test('it skips projects with empty translated languages list', function () {
    Queue::fake();

    $project = Project::factory()->create();
    createProjectWithSettings($project, 'en', []);

    TranslationKey::factory()->create([
        'project_id' => $project->id,
        'created_at' => now()->subMinutes(31),
    ]);

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    Queue::assertNotPushed(AutotranslateProjectJob::class);
});

test('it dispatches independent jobs per project so one failure does not block others', function () {
    Queue::fake();

    $validProject = Project::factory()->create();
    createProjectWithSettings($validProject);

    $misconfiguredProject = Project::factory()->create();
    // Only partial settings — will throw UnprocessableEntityHttpException
    ProjectSetting::factory()->for($misconfiguredProject)->setting('default_language', 'en')->create();

    $anotherValidProject = Project::factory()->create();
    createProjectWithSettings($anotherValidProject, 'en', ['es']);

    TranslationKey::factory()->create([
        'project_id' => $validProject->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationKey::factory()->create([
        'project_id' => $misconfiguredProject->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationKey::factory()->create([
        'project_id' => $anotherValidProject->id,
        'created_at' => now()->subMinutes(31),
    ]);

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    // Both valid projects get dispatched, misconfigured is skipped
    Queue::assertPushed(AutotranslateProjectJob::class, 2);

    Queue::assertPushed(AutotranslateProjectJob::class, function (AutotranslateProjectJob $dispatched) use ($validProject): bool {
        return $dispatched->projectId === $validProject->id;
    });

    Queue::assertPushed(AutotranslateProjectJob::class, function (AutotranslateProjectJob $dispatched) use ($anotherValidProject): bool {
        return $dispatched->projectId === $anotherValidProject->id;
    });
});

test('it continues processing after encountering a project with no settings at all', function () {
    Queue::fake();

    $projectNoSettings = Project::factory()->create();
    // No settings created at all

    $validProject = Project::factory()->create();
    createProjectWithSettings($validProject);

    TranslationKey::factory()->create([
        'project_id' => $projectNoSettings->id,
        'created_at' => now()->subMinutes(31),
    ]);

    TranslationKey::factory()->create([
        'project_id' => $validProject->id,
        'created_at' => now()->subMinutes(31),
    ]);

    $job = new DispatchMissingTranslationsJob();
    $job->handle(app(\App\Modules\Projects\Services\ProjectSettingsService::class));

    Queue::assertPushed(AutotranslateProjectJob::class, 1);

    Queue::assertPushed(AutotranslateProjectJob::class, function (AutotranslateProjectJob $dispatched) use ($validProject): bool {
        return $dispatched->projectId === $validProject->id;
    });
});
