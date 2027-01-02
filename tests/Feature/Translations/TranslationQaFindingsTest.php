<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Data\TranslationQaIssue;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Jobs\CheckProjectTranslationsJob;
use App\Modules\Translations\Models\TranslationGlossary;
use App\Modules\Translations\Models\TranslationGlossaryEntry;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    $this->team = Team::factory()->create();
    $this->user = User::factory()->withTeam($this->team)->create();
    $this->project = Project::factory()->for($this->team)->create();
    qaSettings($this->project, ['de', 'fr']);
    $this->actingAs($this->user);
});

/**
 * @param  list<string>  $languages
 */
function qaSettings(Project $project, array $languages): void
{
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: array_map(fn (string $language): string => language_token($language), $languages),
        target_language_rules: [],
        translation_rules: 'Rules',
        translation_context: 'Context',
        cdn_output_format: 'json',
    ));
}

/**
 * A key with stored texts that were never checked, by language.
 *
 * @param  array<string, string>  $texts
 */
function qaKey(array $texts, ?string $name = null): TranslationKey
{
    $key = TranslationKey::factory()->create(['project_id' => test()->project->id, 'context' => null, ...$name === null ? [] : ['key' => $name]]);

    foreach ($texts as $language => $text) {
        TranslationValue::factory()->create(['translation_key_id' => $key->id, 'language_code' => language_token($language), 'translation_value' => $text, 'version' => 0]);
    }

    return $key;
}

function qaUrl(string $path): string
{
    return '/api/teams/'.test()->team->slug.'/projects/'.test()->project->slug.$path;
}

function qaSave(TranslationKey $key, string $language, int $expectedVersion, string $text): TestResponse
{
    return test()->postJson(qaUrl("/translations/{$key->public_id}/values"), [
        'translations' => [['language_code' => language_token($language), 'value' => $text, 'expected_version' => $expectedVersion]],
    ])->assertOk();
}

/**
 * @return list<string>
 */
function qaChecks(?TranslationKey $key = null): array
{
    return TranslationQaFinding::query()->when($key, fn ($query) => $query->where('translation_key_id', $key->id))
        ->orderBy('id')->get()->map(fn (TranslationQaFinding $finding): string => $finding->check_type->value)->all();
}

function qaDismiss(TranslationQaFinding $finding, int $sourceVersion, int $targetVersion, bool $isDismissed = true): TestResponse
{
    return test()->patchJson(qaUrl("/qa-findings/{$finding->public_id}"), ['is_dismissed' => $isDismissed, 'source_version' => $sourceVersion, 'target_version' => $targetVersion]);
}

test('a saved text is published and its finding explained, kept while it lasts and removed once corrected', function (): void {
    $key = qaKey(['en' => 'Hi {name}']);
    qaSave($key, 'de', 0, 'Hallo {nombre}')
        ->assertJsonPath('data.translations.1.value', 'Hallo {nombre}')
        ->assertJsonPath('data.translations.1.qa_findings.0.message', 'The variable {name} was changed to {nombre}.')
        ->assertJsonPath('data.translations.1.qa_findings.0.severity', 'error')
        ->assertJsonPath('data.translations.1.qa_findings.0.confidence', 'high')
        ->assertJsonPath('data.translations.2.qa_findings', []);
    $finding = TranslationQaFinding::query()->sole();

    qaSave($key, 'de', 1, 'Guten Tag {nombre}');
    expect(TranslationQaFinding::query()->sole()->id)->toBe($finding->id);

    qaSave($key, 'de', 2, 'Guten Tag {name}')->assertJsonPath('data.translations.1.qa_findings', []);
    expect(TranslationQaFinding::query()->count())->toBe(0);
});

test('a terminology finding shows the glossary entry it is about, until the entry has another wording', function (): void {
    $languages = ['project_id' => $this->project->id, 'source_language' => language_token('en'), 'target_language' => language_token('de')];
    TranslationGlossary::factory()->create([...$languages, 'terms' => [
        'load' => ['translation' => 'Ladung', 'meaning' => 'cargo', 'alternatives' => [['translation' => 'Abbuchung', 'meaning' => null]]],
        'charge' => ['translation' => 'Ladung', 'meaning' => 'battery level', 'alternatives' => [['translation' => 'Abbuchung', 'meaning' => 'a payment']]],
    ]]);
    $key = qaKey(['en' => 'Upload the <b>Charge</b>', 'de' => 'Gebühr hochladen']);
    $value = fn (string $language): TranslationValue => $key->translationValues()->where('language_code', language_token($language))->sole();
    app(TranslationQaService::class)->storeAiIssues($key, $value('en'), $value('de'), [
        new TranslationQaIssue(TranslationQaCheck::TerminologyInconsistency, TranslationQaSeverity::Warning, TranslationQaConfidence::High, true, 'Ladung / Abbuchung'),
        new TranslationQaIssue(TranslationQaCheck::ToneMismatch, TranslationQaSeverity::Warning, TranslationQaConfidence::High, true),
    ], true);
    $entries = fn (): array => collect($this->getJson(qaUrl("/translations/{$key->public_id}"))->assertOk()->json('data.translations.1.qa_findings'))->pluck('glossary_entry', 'check')->all();

    expect($entries())->toEqual([
        'terminology_inconsistency' => [
            'source_language' => language_token('en'),
            'target_language' => language_token('de'),
            'term' => 'charge',
            'origin' => 'generated',
            'senses' => [['translation' => 'Ladung', 'meaning' => 'battery level'], ['translation' => 'Abbuchung', 'meaning' => 'a payment']],
        ],
        'tone_mismatch' => null,
    ]);

    TranslationGlossaryEntry::factory()->create([...$languages, 'term' => 'Charge', 'senses' => [['translation' => 'Gebühr', 'meaning' => null]]]);
    expect($entries()['terminology_inconsistency'])->toBeNull();
});

test('a changed source text rechecks every language', function (): void {
    $key = qaKey(['en' => 'Hi {name}', 'de' => 'Hallo {name}', 'fr' => 'Salut {name}']);
    qaSave($key, 'en', 0, 'Hi {first_name}');
    expect(qaChecks())->toBe(['changed_variable', 'changed_variable']);

    qaSave($key, 'en', 1, 'Hello {name}');
    expect(qaChecks())->toBe([]);
});

test('an uploaded source text rechecks the existing translations', function (): void {
    $key = qaKey(['en' => 'Hi {name}', 'de' => 'Hallo {name}'], 'greeting');
    $this->postJson("/api/projects/{$this->project->public_id}/translation-keys", ['entries' => [[
        'translationKey' => 'greeting', 'sourceValue' => 'Hi {name}, you have {count} files', 'sourceLanguage' => 'en',
    ]]])->assertOk();

    expect(qaChecks($key))->toBe(['missing_variable']);
});

test('a changed context rechecks the translations', function (): void {
    qaKey(['en' => 'Use {name} here', 'de' => 'Hier {nombre} verwenden'], 'help');
    $this->postJson("/api/projects/{$this->project->public_id}/translation-keys", ['entries' => [[
        'translationKey' => 'help', 'sourceValue' => 'Use {name} here', 'sourceLanguage' => 'en', 'codeContext' => ['t("help", { name })'],
    ]]])->assertOk();

    expect(qaChecks())->toBe(['changed_variable']);
});

test('imported translations are stored as they are and checked, and a dry run leaves nothing', function (): void {
    $bundle = tempnam(sys_get_temp_dir(), 'qa-import-');
    file_put_contents($bundle, json_encode(['schemaVersion' => 1, 'sourceLanguage' => 'en', 'catalogs' => ['en' => ['files' => '%d files'], 'de' => ['files' => '%s Dateien']]]));
    $arguments = ['project' => $this->project->public_id, 'file' => $bundle];

    $this->artisan('translations:import-catalogs', [...$arguments, '--dry-run' => true])->assertSuccessful();
    expect(TranslationQaFinding::query()->count())->toBe(0);

    $this->artisan('translations:import-catalogs', $arguments)->assertSuccessful();
    unlink($bundle);
    expect(qaChecks())->toBe(['incompatible_format'])
        ->and(TranslationValue::query()->where('language_code', language_token('de'))->sole()->translation_value)->toBe('%s Dateien');
});

test('an existing catalog is checked once without anybody being notified, and its later changes are news', function (): void {
    $key = qaKey(['en' => 'Hi {name}', 'de' => 'Hallo {nombre}', 'fr' => 'Salut {name}']);
    qaKey(['de' => 'Ohne Quelle {x}']);
    $check = fn () => app()->call([new CheckProjectTranslationsJob($this->project->id), 'handle']);
    $check();
    expect(TranslationQaFinding::query()->sole()->is_notifiable)->toBeFalse();

    DB::enableQueryLog();
    $check();
    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/^(insert|update)/i', $query['query']) === 1))->toBeEmpty();

    qaSave($key, 'en', 0, 'Hi {name} and {other}');
    expect(TranslationQaFinding::query()->where('language_code', language_token('fr'))->sole()->is_notifiable)->toBeTrue();
});

test('texts written past the application are checked against the current source text only', function (): void {
    $key = qaKey(['en' => 'Hi {name}', 'de' => 'Hallo {name}']);
    TranslationValue::factory()->create(['translation_key_id' => $key->id, 'language_code' => language_token('en'), 'translation_value' => 'Hi {user}', 'version' => 1]);
    app()->call([new CheckProjectTranslationsJob($this->project->id), 'handle']);

    expect(TranslationQaFinding::query()->sole()->only(['expected', 'actual']))->toBe(['expected' => '{user}', 'actual' => '{name}']);
});

test('a dismissal counts for its discrepancy and versions only and can be taken back', function (): void {
    $key = qaKey(['en' => '<b>Hi</b> {name}']);
    qaSave($key, 'de', 0, 'Hallo {nombre}');
    $variable = TranslationQaFinding::query()->where('check_type', 'changed_variable')->sole();
    $isDismissed = fn (): array => collect($this->getJson(qaUrl("/translations/{$key->public_id}"))->json('data.translations.1.qa_findings'))->pluck('is_dismissed', 'check')->all();

    qaDismiss($variable, 0, 1)->assertOk();
    expect($isDismissed())->toBe(['changed_variable' => true, 'broken_markup' => false]);
    qaDismiss($variable, 0, 1, false)->assertOk();
    expect($isDismissed()['changed_variable'])->toBeFalse();

    qaDismiss($variable, 0, 1)->assertOk();
    qaSave($key, 'de', 1, 'Guten Tag {nombre}');
    expect($isDismissed()['changed_variable'])->toBeFalse();
    qaDismiss($variable, 0, 1)->assertConflict();

    qaDismiss($variable, 0, 2)->assertOk();
    qaSave($key, 'en', 0, '<b>Hello</b> {name}');
    expect($isDismissed()['changed_variable'])->toBeFalse();
});

test('only members of the team can dismiss, and only findings of the named project', function (): void {
    $key = qaKey(['en' => 'Hi {name}']);
    qaSave($key, 'de', 0, 'Hallo');
    $finding = TranslationQaFinding::query()->sole();
    $other = Project::factory()->for($this->team)->create();
    $body = ['is_dismissed' => true, 'source_version' => 0, 'target_version' => 1];

    $this->patchJson("/api/teams/{$this->team->slug}/projects/{$other->slug}/qa-findings/{$finding->public_id}", $body)->assertNotFound();
    $this->actingAs(User::factory()->withTeam()->create());
    qaDismiss($finding, 0, 1)->assertForbidden();
    expect($finding->refresh()->dismissed_at)->toBeNull();
});

test('the list filters by unresolved errors or warnings and counts them', function (): void {
    $error = qaKey(['en' => 'Hi {name}'], 'a.error');
    $warning = qaKey(['en' => "One\nTwo"], 'b.warning');
    $dismissed = qaKey(['en' => 'Bye {name}'], 'c.dismissed');
    qaKey(['en' => 'Fine'], 'd.fine');
    qaSave($error, 'de', 0, 'Hallo');
    qaSave($error, 'fr', 0, 'Salut');
    qaSave($warning, 'de', 0, 'Eins Zwei');
    qaSave($dismissed, 'de', 0, 'Tschüss');
    qaDismiss(TranslationQaFinding::query()->where('translation_key_id', $dismissed->id)->sole(), 0, 1)->assertOk();
    $keys = fn (string $query): array => $this->getJson(qaUrl('/translations'.$query))->assertOk()->json('data.*.key');

    expect($keys('?qa=error'))->toBe(['a.error'])
        ->and($keys('?qa=warning'))->toBe(['b.warning'])
        ->and($keys('?qa=other'))->toHaveCount(4);
    $this->getJson(qaUrl('/translations'))
        ->assertJsonPath('qa', ['language' => null, 'errors' => 2, 'warnings' => 1])
        ->assertJsonPath('data.0.qa.0', ['language' => language_token('de'), 'errors' => 1, 'warnings' => 0])
        ->assertJsonPath('data.2.qa', []);
    $this->getJson('/api/dashboard')->assertOk()
        ->assertJsonPath('projects.0.qa_errors', 2)
        ->assertJsonPath('projects.0.qa_warnings', 1);

    // A language that is no longer translated is not exported, so its findings do not matter.
    qaSettings($this->project, ['de']);
    $this->getJson(qaUrl('/translations?qa=error'))->assertJsonPath('qa.errors', 1);
    $this->getJson('/api/dashboard')->assertJsonPath('projects.0.qa_errors', 1);
});

test('a finding about a wrong choice of wording shows its glossary entry', function (): void {
    TranslationGlossary::factory()->create(['project_id' => $this->project->id, 'source_language' => language_token('en'), 'target_language' => language_token('de'), 'terms' => [
        'message' => ['translation' => 'Nachricht', 'meaning' => 'Text a user sends', 'alternatives' => [['translation' => 'Hinweis', 'meaning' => 'Notice'], ['translation' => 'Meldung', 'meaning' => 'Report']]],
    ]]);
    TranslationGlossary::query()->sole()->update(['terms' => [...TranslationGlossary::query()->sole()->terms, 'note' => ['translation' => 'Hinweis', 'meaning' => null]]]);
    $key = qaKey(['en' => 'Delete message and note', 'de' => 'Hinweis löschen']);
    $value = fn (string $language): TranslationValue => $key->translationValues()->where('language_code', language_token($language))->sole();
    app(TranslationQaService::class)->storeAiIssues($key, $value('en'), $value('de'), [
        new TranslationQaIssue(TranslationQaCheck::TerminologyInconsistency, TranslationQaSeverity::Warning, TranslationQaConfidence::High, true, 'Nachricht / Meldung'),
    ], true);

    $this->getJson(qaUrl("/translations/{$key->public_id}"))->assertOk()->assertJsonPath('data.translations.1.qa_findings.0.glossary_entry.term', 'message');

    // "message" has this wording too, but this is all "note" has.
    TranslationQaFinding::query()->sole()->update(['expected' => 'Hinweis']);
    $this->getJson(qaUrl("/translations/{$key->public_id}"))->assertOk()->assertJsonPath('data.translations.1.qa_findings.0.glossary_entry.term', 'note');
});
