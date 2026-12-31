<?php

use App\Enums\ExternalServiceMode;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\CheckProjectTranslationsJob;
use App\Modules\Translations\Jobs\CheckTranslationQualityJob;
use App\Modules\Translations\Jobs\RunInitialImportAnalysisJob;
use App\Modules\Translations\Models\TranslationGlossary;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\Qa\AiTranslationQaService;
use App\Modules\Translations\Services\Qa\MockAiQaGateway;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use App\Modules\Translations\Services\TranslationGlossaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function setupInitialImportProject(): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'admin']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: 'en',
        translated_languages: ['de', 'fr'],
        target_language_rules: ['de' => 'Use informal tone (du).'],
        translation_rules: 'Be concise.',
        translation_context: 'A project management web app.',
    ));

    return [$user, $team, $project];
}

test('initial import stores source and target translations without overwriting existing values and dispatches jobs on final batch', function () {
    Queue::fake();
    [$user, , $project] = setupInitialImportProject();

    $existingKey = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'nav.home']);
    TranslationValue::factory()->create([
        'translation_key_id' => $existingKey->id,
        'language_code' => 'en',
        'version' => 1,
        'translation_value' => 'Home',
        'is_ai_translation' => false,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $existingKey->id,
        'language_code' => 'de',
        'version' => 1,
        'translation_value' => 'Startseite',
        'is_ai_translation' => false,
    ]);

    $token = $user->createToken('cli-test', ['translations:write', 'translations:read'])->plainTextToken;
    $importId = '11111111-1111-4111-8111-111111111111';

    // Batch 1 of 2: should NOT dispatch post-import jobs yet.
    $batch1 = $this->withToken($token)
        ->postJson("/api/projects/{$project->public_id}/translations/initial-import", [
            'source_language' => 'en',
            'current_batch' => 1,
            'total_batch' => 2,
            'import_id' => $importId,
            'entries' => [
                [
                    'translationKey' => 'nav.home',
                    'sourceValue' => 'Home Changed',
                    'translations' => ['de' => 'Zuhause', 'fr' => 'Accueil'],
                ],
            ],
        ]);

    $batch1->assertOk()
        ->assertJsonPath('data.accepted_keys', 0)
        ->assertJsonPath('data.skipped_keys', 1)
        ->assertJsonPath('data.imported_translations', 1)
        ->assertJsonPath('data.skipped_translations', 1)
        ->assertJsonPath('data.analysis_dispatched', false);

    Queue::assertNothingPushed();

    $deToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('de');
    $frToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('fr');

    // Existing German wording must be preserved, while missing French was imported.
    expect(TranslationValue::query()->where('translation_key_id', $existingKey->id)->where('language_code', $deToken)->latest('version')->value('translation_value'))->toBe('Startseite');
    expect(TranslationValue::query()->where('translation_key_id', $existingKey->id)->where('language_code', $frToken)->latest('version')->value('translation_value'))->toBe('Accueil');

    // Batch 2 of 2: dispatches QA check, autotranslate for missing targets, and analysis jobs.
    $batch2 = $this->withToken($token)
        ->postJson("/api/projects/{$project->public_id}/translations/initial-import", [
            'source_language' => 'en',
            'current_batch' => 2,
            'total_batch' => 2,
            'import_id' => $importId,
            'entries' => [
                [
                    'translationKey' => 'workspace.create',
                    'sourceValue' => 'Create workspace',
                    'translations' => ['de' => 'Arbeitsbereich erstellen'],
                ],
            ],
        ]);

    $batch2->assertOk()
        ->assertJsonPath('data.accepted_keys', 1)
        ->assertJsonPath('data.imported_translations', 1)
        ->assertJsonPath('data.missing_translations', 1)
        ->assertJsonPath('data.analysis_dispatched', true);

    $deToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('de');
    $frToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('fr');

    Queue::assertPushed(CheckProjectTranslationsJob::class, fn ($job) => $job->projectId === $project->id);
    Queue::assertPushed(RunInitialImportAnalysisJob::class, fn ($job) => $job->projectId === $project->id && $job->targetLanguage === $frToken);
    Queue::assertPushed(RunInitialImportAnalysisJob::class, fn ($job) => $job->projectId === $project->id && $job->targetLanguage === $deToken && $job->triggerAutotranslate === true);
});

test('initial import analysis generates glossary from existing translations and stores high-impact AI QA findings', function () {
    config()->set([
        'external_services.mode' => ExternalServiceMode::Mock->value,
    ]);
    [$user, , $project] = setupInitialImportProject();
    $token = $user->createToken('cli-test', ['translations:write', 'translations:read'])->plainTextToken;
    $enToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('en');
    $deToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('de');

    $entries = [
        ['translationKey' => 'workspace.title', 'sourceValue' => 'Workspace settings', 'translations' => ['de' => 'Arbeitsbereich Einstellungen']],
        ['translationKey' => 'workspace.create', 'sourceValue' => 'Create workspace', 'translations' => ['de' => 'Create workspace']],
        ['translationKey' => 'workspace.delete', 'sourceValue' => 'Delete workspace', 'translations' => ['de' => '[WRONG] Abmelden']],
        ['translationKey' => 'workspace.rename', 'sourceValue' => 'Rename workspace', 'translations' => ['de' => 'Arbeitsbereich umbenennen']],
    ];

    Queue::fake();
    $this->withToken($token)
        ->postJson("/api/projects/{$project->public_id}/translations/initial-import", [
            'source_language' => 'en',
            'entries' => $entries,
        ])
        ->assertOk();

    // Run analysis job synchronously.
    $job = new RunInitialImportAnalysisJob($project->id, $enToken, $deToken);
    $job->handle(app(TranslationGlossaryService::class));
    Queue::pushed(CheckTranslationQualityJob::class)->each(fn (CheckTranslationQualityJob $check) => $check->handle(app(AiTranslationQaService::class)));

    // Glossary should be generated from existing corpus.
    $glossary = TranslationGlossary::query()
        ->where('project_id', $project->id)
        ->where('source_language', $enToken)
        ->where('target_language', $deToken)
        ->first();
    expect($glossary)->not->toBeNull();
    expect($glossary->terms['workspace'])->toBe(['translation' => '[mock] workspace', 'meaning' => null]);

    // AI QA findings should be stored as regular TranslationQaFinding rows.
    $untranslatedKey = TranslationKey::query()->where('project_id', $project->id)->where('key', 'workspace.create')->firstOrFail();
    $wrongKey = TranslationKey::query()->where('project_id', $project->id)->where('key', 'workspace.delete')->firstOrFail();

    expect(TranslationQaFinding::query()
        ->where('translation_key_id', $untranslatedKey->id)
        ->where('language_code', $deToken)
        ->where('check_type', TranslationQaCheck::Untranslated)
        ->exists())->toBeTrue();

    expect(TranslationQaFinding::query()
        ->where('translation_key_id', $wrongKey->id)
        ->where('language_code', $deToken)
        ->where('check_type', TranslationQaCheck::MeaningMismatch)
        ->exists())->toBeTrue();

    // Usage should be recorded under TranslationQa feature.
    expect(AiUsageRecord::query()
        ->where('project_id', $project->id)
        ->where('feature', AiUsageFeature::TranslationQa)
        ->exists())->toBeTrue();

    // Deterministic recheck with unchanged versions preserves AI findings.
    app(TranslationQaService::class)->recheck($wrongKey, [$deToken]);
    expect(TranslationQaFinding::query()
        ->where('translation_key_id', $wrongKey->id)
        ->where('language_code', $deToken)
        ->where('check_type', TranslationQaCheck::MeaningMismatch)
        ->exists())->toBeTrue();

    // Manual edit bumps target version and automatically clears stale AI findings without re-running AI QA.
    $latestVersion = (int) TranslationValue::query()->where('translation_key_id', $wrongKey->id)->where('language_code', $deToken)->max('version');
    $this->withToken($token)
        ->postJson("/api/teams/{$project->team->slug}/projects/{$project->slug}/translations/{$wrongKey->public_id}/values", [
            'translations' => [[
                'language_code' => $deToken,
                'value' => 'Arbeitsbereich löschen',
                'expected_version' => $latestVersion,
            ]],
        ])
        ->assertOk();

    expect(TranslationQaFinding::query()
        ->where('translation_key_id', $wrongKey->id)
        ->where('language_code', $deToken)
        ->where('check_type', TranslationQaCheck::MeaningMismatch)
        ->exists())->toBeFalse();
});

test('ai qa asks about a glossary term only when the text uses it and the translation lacks its wording', function () {
    config()->set('external_services.mode', ExternalServiceMode::Mock->value);
    [, , $project] = setupInitialImportProject();
    $enToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('en');
    $deToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('de');
    TranslationGlossary::factory()->create(['project_id' => $project->id, 'terms' => [
        'count' => ['translation' => 'Anzahl', 'meaning' => null],
        'page' => ['translation' => 'Seite', 'meaning' => null],
        'day' => ['translation' => 'Tag', 'meaning' => 'Calendar day'],
    ]]);

    $texts = [
        'placeholder only' => ['{count} books', '{count} Bücher'],
        'plural variable only' => ['{count, plural, one {book} other {books}}', '{count, plural, one {Buch} other {Bücher}}'],
        'wording in a compound' => ['Page number', 'Seitennummer'],
        'wording missing' => ['Count of {count} books', 'Menge der {count} Bücher'],
        'wording inside another word' => ['Every day', 'Jeden Montag'],
        'wording only in a placeholder' => ['Page {name}', 'Blatt {seite}'],
        'term in a plural branch' => ['{n, plural, one {day} other {# days}}', '{n, plural, one {Datum} other {# Daten}}'],
    ];
    foreach ($texts as $name => [$source, $target]) {
        $key = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => $name]);
        foreach ([$enToken => $source, $deToken => $target] as $language => $value) {
            TranslationValue::factory()->create([
                'translation_key_id' => $key->id,
                'language_code' => $language,
                'version' => 1,
                'translation_value' => $value,
                'is_ai_translation' => false,
            ]);
        }
    }

    $gateway = new class extends MockAiQaGateway
    {
        /** @var array<string, array<string, ?string>> meanings by term */
        public array $askedTerms = [];

        public function evaluate(AiProviderCredentials $credentials, array $items, array $context, int $timeoutSeconds): array
        {
            foreach ($items as $item) {
                $this->askedTerms[$item['key']] = array_column($item['glossary_terms'], 'meaning', 'term');
            }

            return parent::evaluate($credentials, $items, $context, $timeoutSeconds);
        }
    };
    app()->instance(MockAiQaGateway::class, $gateway);

    expect(app(AiTranslationQaService::class)->check($project, $enToken, $deToken, $project->translationKeys()->pluck('id')->all(), aiTranslations: false))->toBe(count($texts))
        ->and($gateway->askedTerms)->toBe([
            'placeholder only' => [],
            'plural variable only' => [],
            'wording in a compound' => [],
            'wording missing' => ['count' => null],
            'wording inside another word' => ['day' => 'Calendar day'],
            'wording only in a placeholder' => ['page' => null],
            'term in a plural branch' => ['day' => 'Calendar day'],
        ]);
});

test('retranslate all endpoint queues forced retranslation for flagged keys and overwrites imported manual translations', function () {
    Queue::fake();
    [$user, $team, $project] = setupInitialImportProject();
    $deToken = app(LanguageTokenService::class)->normalizeTokenOrLanguage('de');

    $key = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'billing.cancel']);
    $source = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => 'en',
        'version' => 1,
        'translation_value' => 'Cancel subscription',
        'is_ai_translation' => false,
    ]);
    $target = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => 'de',
        'version' => 1,
        'translation_value' => 'Abo verlängern',
        'is_ai_translation' => false,
    ]);

    TranslationQaFinding::query()->create([
        'project_id' => $project->id,
        'translation_key_id' => $key->id,
        'language_code' => $deToken,
        'source_value_id' => $source->id,
        'target_value_id' => $target->id,
        'fingerprint' => sha1('meaning_mismatch'),
        'check_type' => TranslationQaCheck::MeaningMismatch,
        'severity' => TranslationQaSeverity::Error,
        'confidence' => 'high',
        'repairable' => true,
        'is_notifiable' => false,
    ]);

    $response = $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/qa-findings/retranslate", [
            'severity' => 'error',
        ]);

    $response->assertOk()
        ->assertJsonPath('data.queued_translations', 1)
        ->assertJsonPath('data.queued_keys', 1)
        ->assertJsonPath('data.languages', [$deToken]);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $job) use ($key, $deToken): bool {
        return $job->targetLanguage === $deToken && $job->translationKeyIds === [$key->id];
    });
});
