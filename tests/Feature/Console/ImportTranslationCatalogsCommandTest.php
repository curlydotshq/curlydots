<?php

use App\Models\Project;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function () {
    Bus::fake();
    Http::preventStrayRequests();
    $this->project = Project::factory()->create();
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de'), language_token('da')],
        target_language_rules: [],
        translation_rules: 'Preserve terminology.',
        translation_context: 'Example app UI.',
        cdn_output_format: 'json',
    ));
    $this->bundlePath = tempnam(sys_get_temp_dir(), 'translation-import-');
    $this->bundle = [
        'schemaVersion' => 1,
        'sourceLanguage' => 'en',
        'catalogs' => [
            'en' => ['actions.cancel' => 'Cancel', 'appTitle' => 'Example App'],
            'de' => ['actions.cancel' => 'Abbrechen', 'appTitle' => 'Beispiel-App'],
            'da' => ['actions.cancel' => 'Annuller', 'appTitle' => 'Example App'],
        ],
    ];
});

afterEach(function () {
    @unlink($this->bundlePath);
});

test('imports source and existing translations without dispatching AI or HTTP requests', function () {
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('Imported 2 keys and 6 values; 0 unchanged; 0 empty skipped.')
        ->assertSuccessful();

    expect(TranslationKey::query()->count())->toBe(2);
    expect(TranslationValue::query()->count())->toBe(6);
    expect(TranslationValue::query()->where('is_ai_translation', true)->count())->toBe(0);
    $this->assertDatabaseHas('translation_values', ['language_code' => language_token('de'), 'translation_value' => 'Beispiel-App']);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('a second identical import adds no versions and preserves all wording', function () {
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));
    $arguments = ['project' => $this->project->public_id, 'file' => $this->bundlePath];
    $this->artisan('translations:import-catalogs', $arguments)->assertSuccessful();
    $this->artisan('translations:import-catalogs', $arguments)
        ->expectsOutputToContain('Imported 0 keys and 0 values; 6 unchanged; 0 empty skipped.')
        ->assertSuccessful();
    expect(TranslationValue::query()->count())->toBe(6);
});

test('dry run checks the bundle and persists no keys or values', function () {
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));
    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath, '--dry-run' => true])
        ->expectsOutputToContain('Would import 2 keys and 6 values; 0 unchanged; 0 empty skipped.')
        ->assertSuccessful();
    expect(TranslationKey::query()->count())->toBe(0);
    expect(TranslationValue::query()->count())->toBe(0);
});

test('imports numeric key spellings as distinct strings', function () {
    $this->bundle['catalogs'] = [
        'en' => (object) ['404' => 'Not found', '0404' => 'Reference code', '0' => 'Zero'],
        'de' => (object) ['404' => 'Nicht gefunden'],
        'da' => [],
    ];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $arguments = ['project' => $this->project->public_id, 'file' => $this->bundlePath];
    $this->artisan('translations:import-catalogs', $arguments + ['--dry-run' => true])
        ->expectsOutputToContain('Would import 3 keys and 4 values; 0 unchanged; 0 empty skipped.')
        ->assertSuccessful();
    expect(TranslationKey::query()->count())->toBe(0);

    $this->artisan('translations:import-catalogs', $arguments)
        ->expectsOutputToContain('Imported 3 keys and 4 values; 0 unchanged; 0 empty skipped.')
        ->assertSuccessful();

    expect(TranslationKey::query()->orderBy('key')->pluck('key')->all())->toBe(['0', '0404', '404']);
    $key = $this->project->translationKeys()->where('key', '404')->sole();
    expect($key->translationValues()->pluck('translation_value', 'language_code')->all())->toMatchArray([
        language_token('en') => 'Not found',
        language_token('de') => 'Nicht gefunden',
    ]);

    $this->artisan('translations:import-catalogs', $arguments)
        ->expectsOutputToContain('Imported 0 keys and 0 values; 4 unchanged; 0 empty skipped.')
        ->assertSuccessful();
});

test('imports a value at the text column byte limit', function () {
    $value = str_repeat('é', 32_767).'a';
    $this->bundle['catalogs']['de']['actions.cancel'] = $value;
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->assertSuccessful();

    $key = $this->project->translationKeys()->where('key', 'actions.cancel')->sole();
    expect($key->translationValues()->where('language_code', language_token('de'))->value('translation_value'))
        ->toBe($value);
});

test('rejects a value above the text column byte limit before writing', function (bool $dryRun) {
    $this->bundle['catalogs']['de']['actions.cancel'] = str_repeat('é', 32_768);
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', [
        'project' => $this->project->public_id,
        'file' => $this->bundlePath,
        '--dry-run' => $dryRun,
    ])
        ->expectsOutputToContain('Value for "actions.cancel" (de) exceeds 65,535 bytes.')
        ->assertFailed();

    expect(TranslationKey::query()->count())->toBe(0);
    expect(TranslationValue::query()->count())->toBe(0);
})->with(['import' => false, 'dry run' => true]);

test('a conflict rolls back earlier keys and protects an existing manual edit', function () {
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'appTitle']);
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Existing manual brand wording',
        'is_ai_translation' => false,
    ]);
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));
    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('Import conflict')
        ->assertFailed();
    expect(TranslationKey::query()->count())->toBe(1);
    expect(TranslationValue::query()->count())->toBe(1);
    $this->assertDatabaseHas('translation_values', ['translation_value' => 'Existing manual brand wording']);
    Bus::assertNothingDispatched();
});

test('rejects a target language absent from project settings before writing', function () {
    $this->bundle['catalogs']['fr'] = ['appTitle' => 'Example App'];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));
    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('Language fr matches no configured language')
        ->assertFailed();
    expect(TranslationKey::query()->count())->toBe(0);
});

test('preserves target-only keys without inventing source text or queuing translation work', function () {
    $this->bundle['catalogs']['de']['pending.source'] = 'Bereits übersetzt';
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));
    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('Imported 3 keys and 7 values; 0 unchanged; 0 empty skipped.')
        ->assertSuccessful();
    $key = TranslationKey::query()->where('key', 'pending.source')->firstOrFail();
    expect($key->translationValues()->count())->toBe(1);
    expect($key->translationValues()->first()->language_code)->toBe(language_token('de'));
    Bus::assertNothingDispatched();
});

test('rejects source mismatch, non-string values, lists and malformed JSON', function (string $invalidCase) {
    if ($invalidCase === 'source') {
        $this->bundle['sourceLanguage'] = 'de';
    } elseif ($invalidCase === 'object') {
        $this->bundle['catalogs']['da']['appTitle'] = ['nested' => 'Invalid'];
    } elseif ($invalidCase === 'list') {
        $this->bundle['catalogs']['da'] = ['Invalid catalog'];
    }
    file_put_contents($this->bundlePath, $invalidCase === 'json' ? '{bad json' : json_encode($this->bundle, JSON_THROW_ON_ERROR));
    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])->assertFailed();
    expect(TranslationKey::query()->count())->toBe(0);
    expect(TranslationValue::query()->count())->toBe(0);
})->with(['source', 'object', 'list', 'json']);

test('rejects whitespace-only catalog keys before writing any translations', function (string $key) {
    $this->bundle['catalogs']['de'][$key] = 'Abbrechen';
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('Catalogs must map nonempty keys')
        ->assertFailed();

    expect(TranslationKey::query()->count())->toBe(0);
    expect(TranslationValue::query()->count())->toBe(0);
})->with(['spaces' => '   ', 'nonbreaking space' => "\u{00A0}"]);

test('preserves surrounding whitespace on nonblank catalog keys and values', function () {
    $this->bundle['catalogs']['en'][' title '] = "\u{00A0}Title ";
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->assertSuccessful();

    $key = $this->project->translationKeys()->where('key', ' title ')->sole();
    expect($key->key)->toBe(' title ');
    expect($key->translationValues()->sole()->translation_value)->toBe("\u{00A0}Title ");
});

test('skips blank values so they stay missing and report the gaps the sweep will fill', function (string $source, string $target) {
    $this->bundle['catalogs']['en']['empty.target'] = 'Hello';
    $this->bundle['catalogs']['de']['empty.target'] = $target;
    $this->bundle['catalogs']['en']['empty.source'] = $source;
    $this->bundle['catalogs']['de']['empty.source'] = 'Leer';
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('Imported 4 keys and 8 values; 0 unchanged; 2 empty skipped.')
        ->expectsOutputToContain('machine-translate 2 missing target values')
        ->assertSuccessful();

    $emptyTarget = TranslationKey::query()->where('key', 'empty.target')->sole();
    expect($emptyTarget->translationValues()->pluck('translation_value', 'language_code')->all())
        ->toBe([language_token('en') => 'Hello']);
    $emptySource = TranslationKey::query()->where('key', 'empty.source')->sole();
    expect($emptySource->translationValues()->pluck('translation_value', 'language_code')->all())
        ->toBe([language_token('de') => 'Leer']);

    expect(app(\App\Modules\Translations\Services\TranslationKeyUploadService::class)
        ->getExistingSourceKeys($this->project, language_token('en'))->sort()->values()->all())
        ->toBe(['actions.cancel', 'appTitle', 'empty.target']);
})->with([
    'spaces and empty text' => ['   ', ''],
    'Unicode whitespace' => ["\u{00A0}", " \u{00A0} "],
]);

test('lists every conflict in one run and imports nothing', function () {
    foreach (['appTitle' => 'Manual brand', 'actions.cancel' => 'Manual cancel'] as $keyName => $wording) {
        $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => $keyName]);
        TranslationValue::factory()->create([
            'translation_key_id' => $key->id,
            'language_code' => language_token('da'),
            'translation_value' => $wording,
            'is_ai_translation' => false,
        ]);
    }
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('Import conflicts in 2 values')
        ->expectsOutputToContain('appTitle (da): stored "Manual brand", bundle "Example App"')
        ->expectsOutputToContain('actions.cancel (da): stored "Manual cancel", bundle "Annuller"')
        ->assertFailed();

    expect(TranslationValue::query()->count())->toBe(2);
});

test('maps bundle languages by exact token, formality, then parent or child region', function () {
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: language_token('en-US'),
        translated_languages: [language_token('de', 'formal'), language_token('da'), language_token('pt-BR')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    $this->bundle['catalogs'] = [
        'en' => ['appTitle' => 'Example App'],
        'de_DE' => ['appTitle' => 'Beispiel-App'],
        'da' => ['appTitle' => 'Example App DK'],
        'pt' => ['appTitle' => 'Exémplo'],
    ];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('en → en-US (region)')
        ->expectsOutputToContain('de_DE → de (formal) (region)')
        ->expectsOutputToContain('da → da (exact)')
        ->expectsOutputToContain('pt → pt-BR (region)')
        ->assertSuccessful();

    $key = TranslationKey::query()->where('key', 'appTitle')->sole();
    expect($key->translationValues()->pluck('translation_value', 'language_code')->all())->toMatchArray([
        language_token('en-US') => 'Example App',
        language_token('de', 'formal') => 'Beispiel-App',
        language_token('pt-BR') => 'Exémplo',
    ]);
});

test('refuses ambiguous, sibling-region and unconfigured languages', function (string $bundleLanguage, string $message) {
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de'), language_token('de', 'formal'), language_token('pt-BR'), language_token('fr-CA'), language_token('fr-FR')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    $this->bundle['catalogs'] = ['en' => ['appTitle' => 'Example App'], $bundleLanguage => ['appTitle' => 'X']];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain($message)
        ->assertFailed();
    expect(TranslationKey::query()->count())->toBe(0);
})->with([
    'two regions' => ['fr', 'Language fr matches fr-CA, fr-FR'],
    'sibling region' => ['pt-PT', 'Language pt-PT matches no configured language'],
    'formality without neutral' => ['de-AT', 'Language de-AT matches de, de (formal)'],
    'unconfigured' => ['sv', 'Language sv matches no configured language'],
]);

test('an import before a queued job from an earlier push keeps the imported wording', function () {
    \Illuminate\Support\Facades\Redis::shouldReceive('command')->andReturn(true);
    app(\App\Modules\Translations\Actions\StoreTranslationKeys::class)->execute($this->project, ['entries' => [
        ['translationKey' => 'actions.cancel', 'sourceValue' => 'Cancel', 'sourceLanguage' => 'en'],
    ]]);
    $queuedJob = null;
    Bus::assertBatched(function ($batch) use (&$queuedJob): bool {
        $queuedJob = $batch->jobs->first(fn ($job) => $job->targetLanguage === language_token('de'));

        return $queuedJob !== null;
    });

    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));
    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->assertSuccessful();

    $ai = \Mockery::mock(\App\Modules\Translations\Services\AiTranslationService::class);
    $ai->shouldReceive('wasPaid')->andReturnFalse();
    $ai->shouldNotReceive('translateFromLanguage');
    $queuedJob->handle($ai, app(\App\Modules\Translations\Repositories\TranslationValueRepository::class));

    $key = TranslationKey::query()->where('key', 'actions.cancel')->sole();
    $german = $key->translationValues()->where('language_code', language_token('de'))->get();
    expect($german)->toHaveCount(1)
        ->and($german->first()->translation_value)->toBe('Abbrechen')
        ->and($german->first()->is_ai_translation)->toBeFalse();
});

test('a sibling region cannot stand in for the declared source catalog', function () {
    $this->bundle['sourceLanguage'] = 'en-US';
    $this->bundle['catalogs'] = ['en-GB' => ['colour' => 'Colour']];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->assertFailed();
    expect(TranslationKey::query()->count())->toBe(0);
});

test('the declared source catalog accepts equivalent language spellings before region fallback', function () {
    $this->bundle['sourceLanguage'] = 'en-US';
    $this->bundle['catalogs'] = ['en_us' => ['colour' => 'Color']];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->assertSuccessful();
    expect(TranslationValue::query()->sole()->language_code)->toBe(language_token('en'));
});

test('the source catalog maps to the default even when another configured language shares its tag', function (string $default, array $targets, string $bundleSource) {
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: $default,
        translated_languages: $targets,
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    $this->bundle['sourceLanguage'] = $bundleSource;
    $this->bundle['catalogs'] = [$bundleSource => ['appTitle' => 'Example App']];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->assertSuccessful();

    expect(TranslationValue::query()->sole()->language_code)->toBe($default);
})->with([
    'en against en-US and en-GB' => [language_token('en-US'), [language_token('en-GB')], 'en'],
    'de against formal and informal' => [language_token('de', 'formal'), [language_token('de', 'informal')], 'de'],
]);

test('matches only real regions, keeps explicit formality and compares private-use tags exactly', function (string $bundleLanguage, ?string $expected, string $message) {
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('zh'), language_token('de', 'informal'), language_token('und-x-Pirate'), language_token('und-x-pirate-v2')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    $this->bundle['catalogs'] = ['en' => ['appTitle' => 'Example App'], $bundleLanguage => ['appTitle' => 'X']];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $command = $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain($message);

    if ($expected === null) {
        $command->assertFailed()->run();
        expect(TranslationKey::query()->count())->toBe(0);

        return;
    }

    $command->assertSuccessful()->run();
    expect(TranslationValue::query()->where('translation_value', 'X')->sole()->language_code)->toBe($expected);
})->with([
    'script subtag is not a region' => ['zh-Hant', null, 'Language zh-Hant matches no configured language. Configured: en, zh, de (informal), und-x-Pirate, und-x-pirate-v2.'],
    'explicit formal does not land on informal' => ['{"l":"de","f":"formal"}', null, 'matches no configured language'],
    'plain und does not match a custom language' => ['und', null, 'Language und matches no configured language'],
    'private-use tags ignore case' => ['und-x-pirate', language_token('und-x-Pirate'), 'und-x-pirate → und-x-Pirate (exact)'],
    'private-use tags are not regions' => ['und-x-pirate-v3', null, 'Language und-x-pirate-v3 matches no configured language'],
]);

test('names both bundle languages when they map to one configured language', function () {
    $this->bundle['catalogs']['de-DE'] = ['appTitle' => 'Beispiel-App DE'];
    file_put_contents($this->bundlePath, json_encode($this->bundle, JSON_THROW_ON_ERROR));

    $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $this->bundlePath])
        ->expectsOutputToContain('Bundle languages de and de-DE both map to de. Keep only one of them.')
        ->assertFailed();
    expect(TranslationKey::query()->count())->toBe(0);
});
