<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Actions\StoreTranslationKeys;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\AiTranslationClient;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\NounExtractionService;
use App\Modules\Translations\Services\ProjectTranslationService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Exceptions::fake();
    Redis::shouldReceive('command')->andReturn(true)->byDefault();
    $this->mock(NounExtractionService::class)->shouldReceive('extract')->andReturn([])->byDefault();
    $this->project = Project::factory()->create();
    saveSourceLanguage($this->project, 'en');
    $this->key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'created_at' => now()->subDay()]);
});

function saveSourceLanguage(Project $project, string $language): void
{
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token($language),
        translated_languages: [language_token('de'), language_token('fr')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
}

/** Saves a value the way the app does, on top of the latest version. */
function saveValue(TranslationKey $key, string $language, string $value): void
{
    $latest = app(TranslationValueRepository::class)->getLatestValuesForKey($key)->get(language_token($language));
    app(ProjectTranslationService::class)->updateValues($key, [[
        'language_code' => $language, 'value' => $value, 'expected_version' => $latest->version ?? 0,
    ]]);
}

function latestValue(TranslationKey $key, string $language): ?TranslationValue
{
    return app(TranslationValueRepository::class)->getLatestValuesForKey($key)->get(language_token($language));
}

/** @return array<string, list<int>> */
function outdatedKeyIds(Project $project, string $source = 'en'): array
{
    return app(TranslationValueRepository::class)
        ->getOutdatedKeyIdsByLanguage($project->id, language_token($source), [language_token('de'), language_token('fr')]);
}

/** Runs the German job and returns the prompts it sent. */
function translateGerman(TranslationKey $key, string|Closure $answer): array
{
    $client = Mockery::mock(AiTranslationClient::class);
    $client->shouldReceive('keptOutput')->andReturnNull();
    $client->shouldReceive('bindOutput');
    $client->shouldReceive('forgetOutput');
    $prompts = [];
    $client->shouldReceive('translate')->andReturnUsing(function (string $prompt) use (&$prompts, $answer): string {
        $prompts[] = $prompt;

        return json_encode(['translated_value' => is_string($answer) ? $answer : $answer()]);
    });
    app()->instance(AiTranslationClient::class, $client);
    app()->call([new BatchTranslateTranslationKeysJob([$key->id], language_token('de'), language_token('en'), processingMode: AiProcessingMode::Standard), 'handle'], [
        'aiTranslationService' => app(AiTranslationService::class),
    ]);

    Exceptions::assertNothingReported();

    return $prompts;
}

test('a manual translation is revised from the source it was made from, not the version before the newest', function (): void {
    saveValue($this->key, 'en', 'Delete project');
    saveValue($this->key, 'de', 'Projekt entfernen');
    saveValue($this->key, 'en', 'Remove project');
    saveValue($this->key, 'en', 'Delete <b>this</b> project');

    $prompts = translateGerman($this->key, '<b>Dieses</b> Projekt entfernen');

    expect($prompts)->toHaveCount(1)
        ->and($prompts[0])->toContain('<text_to_translate>Delete &lt;b&gt;this&lt;/b&gt; project</text_to_translate>')
        ->toContain('<source_value>Delete project</source_value>')
        ->toContain('<target_value>Projekt entfernen</target_value>')
        ->not->toContain('Remove project');
    $target = latestValue($this->key, 'de');
    expect($target->translation_value)->toBe('<b>Dieses</b> Projekt entfernen')
        ->and($target->is_ai_translation)->toBeTrue()
        ->and($target->version)->toBe(2)
        ->and(outdatedKeyIds($this->project))->toBe([]);
});

test('a missing translation gets no revision instructions', function (): void {
    saveValue($this->key, 'en', 'Save');

    expect(translateGerman($this->key, 'Speichern')[0])->not->toContain('previous_translation')
        ->and(latestValue($this->key, 'de')->source_value_id)->toBe(latestValue($this->key, 'en')->id);
});

test('an unchanged answer keeps the manual version and marks it current', function (): void {
    saveValue($this->key, 'en', 'Save chnages');
    saveValue($this->key, 'de', ' Änderungen sichern ');
    saveValue($this->key, 'en', 'Save changes');
    expect(outdatedKeyIds($this->project))->toBe([language_token('de') => [$this->key->id]]);

    translateGerman($this->key, 'Änderungen sichern');

    $target = latestValue($this->key, 'de');
    expect($target->version)->toBe(1)
        ->and($target->translation_value)->toBe(' Änderungen sichern ')
        ->and($target->is_ai_translation)->toBeFalse()
        ->and(outdatedKeyIds($this->project))->toBe([]);
});

test('a source that changes back is revised again instead of restoring the old translation', function (): void {
    saveValue($this->key, 'en', 'Save');
    saveValue($this->key, 'de', 'Sichern');
    saveValue($this->key, 'en', 'Save all');
    translateGerman($this->key, 'Alles sichern');
    saveValue($this->key, 'en', 'Save');

    expect(translateGerman($this->key, 'Speichern'))->toHaveCount(1)
        ->and(latestValue($this->key, 'de')->translation_value)->toBe('Speichern');
});

test('a translation is not sent to the AI when its source changed back before it was revised', function (): void {
    saveValue($this->key, 'en', 'Save');
    saveValue($this->key, 'de', 'Sichern');
    saveValue($this->key, 'en', 'Save all');
    saveValue($this->key, 'en', 'Save');

    expect(translateGerman($this->key, 'Speichern'))->toBe([])
        ->and(latestValue($this->key, 'de')->translation_value)->toBe('Sichern')
        ->and(outdatedKeyIds($this->project))->toBe([]);
});

test('an edit saved while the AI works wins', function (): void {
    saveValue($this->key, 'en', 'Save');
    saveValue($this->key, 'de', 'Sichern');
    saveValue($this->key, 'en', 'Save all');
    $locks = Mockery::spy(TranslationDispatchLockService::class);
    app()->instance(TranslationDispatchLockService::class, $locks);

    translateGerman($this->key, function (): string {
        saveValue($this->key, 'de', 'Alles sichern');

        return 'Alles speichern';
    });

    expect(latestValue($this->key, 'de')->translation_value)->toBe('Alles sichern')
        ->and(outdatedKeyIds($this->project))->toBe([]);
    $locks->shouldHaveReceived('release')->with($this->key->id, language_token('de'));
});

test('translations from before tracking are left alone until their source changes', function (): void {
    $values = TranslationValue::factory()->for($this->key);
    $madeFrom = $values->create(['language_code' => 'en', 'translation_value' => 'Save', 'version' => 1]);
    $target = $values->create(['language_code' => 'de', 'translation_value' => 'Sichern', 'version' => 1]);
    $values->create(['language_code' => 'en', 'translation_value' => 'Save all', 'version' => 2]);

    expect(outdatedKeyIds($this->project))->toBe([])
        ->and(translateGerman($this->key, 'Speichern'))->toBe([]);

    saveValue($this->key, 'en', 'Save everything');

    expect($target->refresh()->source_value_id)->toBe($madeFrom->id)
        ->and(latestValue($this->key, 'en')->source_value_id)->toBeNull()
        ->and(outdatedKeyIds($this->project))->toBe([language_token('de') => [$this->key->id]]);
});

test('the first source text keeps imported translations and later changes revise them', function (): void {
    saveValue($this->key, 'de', 'Sichern');
    saveValue($this->key, 'en', 'Save');

    expect(outdatedKeyIds($this->project))->toBe([])
        ->and(translateGerman($this->key, 'Speichern'))->toBe([]);

    saveValue($this->key, 'en', 'Save all');

    expect(outdatedKeyIds($this->project))->toBe([language_token('de') => [$this->key->id]]);
});

test('switching the default language does not make every translation outdated', function (): void {
    saveValue($this->key, 'en', 'Save');
    saveValue($this->key, 'de', 'Sichern');
    saveValue($this->key, 'fr', 'Enregistrer');
    saveValue($this->key, 'fr', 'Sauvegarder');
    saveSourceLanguage($this->project, 'fr');

    expect(outdatedKeyIds($this->project, 'fr'))->toBe([]);
});

test('the scheduled run queues and revises outdated translations', function (): void {
    saveValue($this->key, 'en', 'Save');
    saveValue($this->key, 'de', 'Sichern');
    saveValue($this->key, 'fr', 'Enregistrer');
    saveValue($this->key, 'en', 'Save all');
    saveValue($this->key, 'fr', 'Tout enregistrer');

    app()->call([new AutotranslateProjectJob($this->project->id), 'handle']);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn ($job): bool => $job->targetLanguage === language_token('de')
        && $job->translationKeyIds === [$this->key->id]);

    $job = Queue::pushed(BatchTranslateTranslationKeysJob::class)->sole();
    $job->processingMode = AiProcessingMode::Standard;
    $service = Mockery::mock(AiTranslationService::class);
    $service->shouldReceive('bindOutput');
    $service->shouldReceive('forgetOutput');
    $service->shouldReceive('keptOutput')->andReturnNull();
    $service->shouldReceive('translateFromLanguage')->once()->andReturn(['translated_value' => 'Alles sichern']);
    $job->handle($service, app(TranslationValueRepository::class));

    expect(latestValue($this->key, 'de')->translation_value)->toBe('Alles sichern')
        ->and(outdatedKeyIds($this->project))->toBe([]);
});

test('saving a source and a translation together queues a run and keeps that translation current', function (): void {
    saveValue($this->key, 'en', 'Save');
    saveValue($this->key, 'de', 'Sichern');
    saveValue($this->key, 'fr', 'Enregistrer');
    Queue::fake();

    app(ProjectTranslationService::class)->updateValues($this->key, [
        ['language_code' => 'de', 'value' => 'Alles sichern', 'expected_version' => 1],
        ['language_code' => 'en', 'value' => 'Save all', 'expected_version' => 1],
    ]);

    Queue::assertPushed(AutotranslateProjectJob::class, 1);
    expect(outdatedKeyIds($this->project))->toBe([language_token('fr') => [$this->key->id]]);
});

test('an upload translates changed text but not changed code context', function (): void {
    saveValue($this->key, 'en', 'Save');
    saveValue($this->key, 'de', 'Sichern');
    $upload = fn (string $value, string $context): array => app(StoreTranslationKeys::class)->execute($this->project, ['entries' => [[
        'translationKey' => $this->key->key, 'sourceValue' => $value, 'sourceLanguage' => language_token('en'), 'codeContext' => $context,
    ]]]);
    Bus::fake();

    expect($upload('Save', 'moved.vue:9')['accepted'])->toBe(1)
        ->and($this->key->refresh()->context)->toBe('moved.vue:9');
    Bus::assertNothingBatched();

    $upload('Save all', 'moved.vue:9');
    Bus::assertBatched(fn ($batch): bool => $batch->jobs->every(fn ($job): bool => $job->translationKeyIds === [$this->key->id]));
});

test('the key list returns current source texts only on request', function (): void {
    $team = Team::factory()->create();
    $this->project->update(['team_id' => $team->id]);
    $this->actingAs(User::factory()->asTeamOwner($team)->create());
    $url = "/api/projects/{$this->project->public_id}/translation-keys";

    expect($this->getJson("{$url}?includeSourceValues=1")->assertOk()->getContent())->toContain('"sourceValues":{}');

    saveValue($this->key, 'en', 'Save');
    saveValue($this->key, 'en', 'Save all');
    saveValue($this->key, 'de', 'Sichern');

    $this->getJson("{$url}?includeSourceValues=1")->assertExactJson(['data' => [
        'keys' => [$this->key->key], 'sourceValues' => [$this->key->key => 'Save all'],
    ]]);
    $this->getJson($url)->assertExactJson(['data' => ['keys' => [$this->key->key]]]);

    $this->project->settings()->delete();
    $this->getJson("{$url}?includeSourceValues=1")->assertExactJson(['data' => ['keys' => [$this->key->key]]]);
});
