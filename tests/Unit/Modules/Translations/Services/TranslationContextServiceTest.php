<?php

use App\Models\Project;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\TranslationContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeTime();
    $this->project = Project::factory()->create();
});

function addTranslation(string $key, string $source, string $target, bool $isAi = false, int $ageInDays = 0, ?int $sourceAgeInDays = null): TranslationKey
{
    $translationKey = TranslationKey::factory()->create(['project_id' => test()->project->id, 'key' => $key]);

    foreach ([['en', $source, false, $sourceAgeInDays ?? $ageInDays], ['de', $target, $isAi, $ageInDays]] as [$language, $value, $ai, $age]) {
        TranslationValue::factory()->create([
            'translation_key_id' => $translationKey->id,
            'language_code' => $language,
            'translation_value' => $value,
            'is_ai_translation' => $ai,
            'created_at' => now()->subDays($age),
        ]);
    }

    return $translationKey;
}

/**
 * @return list<string>
 */
function exampleKeysFor(string $source, int $maxExamples = 10): array
{
    config()->set('ai_translation.max_context_examples', $maxExamples);
    $translationKey = TranslationKey::factory()->create(['project_id' => test()->project->id, 'key' => 'new.key']);
    $result = app(TranslationContextService::class)->buildExamples($translationKey, 'en', 'de', $source);

    return array_column($result['examples'], 'source_key');
}

test('it prefers whole and inflected words over partial matches regardless of key order', function () {
    addTranslation('a', 'Discount applied', 'Rabatt angewendet');
    addTranslation('b', 'Unrelated text', 'Anderer Text');
    addTranslation('c', 'Count rows', 'Zeilen zählen');
    addTranslation('d', 'Active users', 'Aktive Nutzer');

    expect(exampleKeysFor('User count'))->toBe(['d', 'c', 'a']);
});

test('it shows identical texts first and does not repeat the same pair', function () {
    foreach (range(1, 12) as $number) {
        addTranslation("a.{$number}", "Save file {$number}", "Datei {$number} sichern");
    }
    addTranslation('x', 'Save', 'Speichern', isAi: true);
    addTranslation('y', 'save', 'speichern', isAi: true);

    $keys = exampleKeysFor('Save');

    expect($keys)->toHaveCount(10)
        ->and($keys[0])->toBeIn(['x', 'y'])
        ->and(array_intersect(['x', 'y'], $keys))->toHaveCount(1);
});

test('it covers every term before adding more examples for one term', function () {
    foreach (range(1, 8) as $number) {
        addTranslation("a.{$number}", "Invoice {$number}", "Rechnung {$number}");
    }
    addTranslation('z', 'The long and detailed description of a team', 'Die lange und ausführliche Beschreibung eines Teams');

    expect(exampleKeysFor('Invoice team', 2))->toContain('z');
});

test('it ranks a new human correction above an old ai translation', function () {
    addTranslation('a.old', 'Account overview', 'Kontoübersicht', isAi: true, ageInDays: 700);
    addTranslation('b.corrected', 'Account settings', 'Account-Einstellungen');

    expect(exampleKeysFor('Account'))->toBe(['b.corrected', 'a.old']);
});

test('it trusts ai translations more with age unless their source changed later', function () {
    addTranslation('a.new', 'Account overview', 'Accountübersicht', isAi: true);
    addTranslation('b.outdated', 'Account settings', 'Accounteinstellungen', isAi: true, ageInDays: 200, sourceAgeInDays: 0);
    addTranslation('c.month', 'Account deletion', 'Kontolöschung', isAi: true, ageInDays: 30);
    addTranslation('d.old', 'Account security', 'Kontosicherheit', isAi: true, ageInDays: 90);

    expect(exampleKeysFor('Account'))->toBe(['d.old', 'c.month', 'a.new', 'b.outdated']);
});

test('it ranks the newer of two human translations first', function () {
    addTranslation('a', 'Account overview', 'Kontoübersicht', ageInDays: 100);
    addTranslation('b', 'Account settings', 'Account-Einstellungen');

    expect(exampleKeysFor('Account'))->toBe(['b', 'a']);
});

test('it uses the latest value and excludes the key itself', function () {
    $translationKey = addTranslation('users.title', 'All users', 'Alle Benutzer', isAi: true);
    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => 'de',
        'translation_value' => 'Alle Nutzer',
        'version' => 1,
    ]);
    $ownKey = addTranslation('users.own', 'All users', 'Eigener Wert');

    $result = app(TranslationContextService::class)->buildExamples($ownKey, 'en', 'de', 'All users');

    expect($result['examples'])->toBe([[
        'source_key' => 'users.title',
        'source_value' => 'All users',
        'target_value' => 'Alle Nutzer',
        'origin' => 'human',
    ]]);
});

test('it finds inflected examples and ignores function words and placeholders', function () {
    addTranslation('a', 'The end of the trial', 'Das Ende der Testphase');
    addTranslation('b', 'Discount applied', 'Rabatt angewendet');
    addTranslation('c', 'Count rows', 'Zeilen zählen');
    addTranslation('d', 'Active categories', 'Aktive Kategorien');

    expect(exampleKeysFor('The count of the category {trial}'))->toBe(['d', 'c', 'b']);
});

test('consistent human terms are inferred from aligned current translations and conflicts remove the preference', function () {
    addTranslation('one', 'Download certificate', 'Zertifikat herunterladen');
    addTranslation('two', 'Your certificate', 'Dein Zertifikat');
    addTranslation('three', 'With certificate', 'Mit Zertifikat');
    addTranslation('ai', 'New certificate', 'Neue Urkunde', true);
    addTranslation('stale', 'Old certificate', 'Alte Urkunde', false, 4, 1);
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id]);
    $lookup = fn () => app(TranslationContextService::class)->buildExamples($key, 'en', 'de', 'Save certificate')['suggestions'];
    expect($lookup())->toBe([['term' => 'certificate', 'translation' => 'Zertifikat', 'meaning' => 'Same usage as the human translations']]);
    addTranslation('conflict', 'Print certificate', 'Urkunde drucken');
    expect($lookup())->toBe([]);
});

test('a human label needs corroboration and project terminology never overrides a conflicting human example', function () {
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id]);
    $lookup = fn () => app(TranslationContextService::class)->buildExamples($key, 'en', 'de', 'Check headspace')['suggestions'];
    addTranslation('label', 'Headspace', 'Kopfraum');
    expect($lookup())->toBe([]);
    addTranslation('example', 'Leave headspace', 'Kopfraum lassen');
    expect(array_column($lookup(), 'translation'))->toBe(['Kopfraum']);
    addTranslation('second', 'Headspace', 'Luftraum');
    expect($lookup())->toBe([]);
});

test('repeated labels and placeholder names cannot corroborate a human preference', function () {
    addTranslation('one', 'Certificate', 'Urkunde');
    addTranslation('two', 'Certificate', 'Urkunde');
    addTranslation('template', 'Open {{certificate}}', 'Urkunde öffnen');
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id]);
    $lookup = fn () => app(TranslationContextService::class)->buildExamples($key, 'en', 'de', 'Save certificate')['suggestions'];
    expect($lookup())->toBe([]);
    addTranslation('real', 'View certificate', 'Urkunde anzeigen');
    addTranslation('template2', 'Print {{certificate}}', 'Drucken');
    expect(array_column($lookup(), 'translation'))->toBe(['Urkunde']);
});
