<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationGlossary;
use App\Modules\Translations\Models\TranslationGlossaryEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->users()->attach($this->user, ['role' => 'member']);
    $this->project = Project::factory()->for($this->team)->create();
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData('en', ['de', 'ja'], [], 'Be clear', 'An app', 'json'));
    $this->url = "/api/teams/{$this->team->slug}/projects/{$this->project->slug}/glossary";
    $this->actingAs($this->user);
});

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function glossaryInput(array $changes = []): array
{
    return [
        'source_language' => language_token('en'),
        'target_language' => language_token('de'),
        'term' => 'Workspace',
        'senses' => [['translation' => 'Teambereich', 'meaning' => null]],
        ...$changes,
    ];
}

/**
 * @return list<array{string, string, string, list<string>}>
 */
function listedGlossary(string $query = ''): array
{
    return array_map(
        static fn (array $row): array => [$row['term'], json_decode($row['target_language'], true)['l'], $row['origin'], array_column($row['senses'], 'translation')],
        test()->getJson(test()->url.$query)->assertOk()->json('data'),
    );
}

test('the list shows generated answers and own entries of all languages, without rejected or removed terms', function (): void {
    TranslationGlossary::factory()->create(['project_id' => $this->project->id, 'terms' => [
        'workspace' => ['translation' => 'Arbeitsbereich', 'meaning' => 'shared area of a team'],
        'grain' => ['translation' => 'Knolle', 'meaning' => 'Kefir culture', 'alternatives' => [['translation' => 'Korn', 'meaning' => 'Cereal']]],
        'board' => ['translation' => 'Tafel', 'meaning' => null],
        'rejected' => null,
        'left out' => false,
        '2fa' => ['translation' => '2FA', 'meaning' => null],
    ]]);
    TranslationGlossary::factory()->create(); // Another project.
    TranslationGlossaryEntry::factory()->create(['project_id' => $this->project->id, 'term' => 'Workspace']);
    TranslationGlossaryEntry::factory()->create(['project_id' => $this->project->id, 'term' => 'Workspace', 'target_language' => language_token('ja'), 'senses' => [['translation' => 'ワークスペース', 'meaning' => null]]]);
    TranslationGlossaryEntry::factory()->removed()->create(['project_id' => $this->project->id, 'term' => 'board']);

    expect(listedGlossary())->toBe([
        ['2fa', 'de', 'generated', ['2FA']],
        ['grain', 'de', 'generated', ['Knolle', 'Korn']],
        ['Workspace', 'de', 'user', ['Teambereich']],
        ['Workspace', 'ja', 'user', ['ワークスペース']],
    ])
        ->and(listedGlossary('?origin=generated&search=CEREAL'))->toBe([['grain', 'de', 'generated', ['Knolle', 'Korn']]])
        ->and(listedGlossary('?target_language='.urlencode(language_token('ja'))))->toBe([['Workspace', 'ja', 'user', ['ワークスペース']]])
        ->and(listedGlossary('?search=arbeitsbereich'))->toBe([]);
});

test('the list is paged', function (): void {
    TranslationGlossary::factory()->create(['project_id' => $this->project->id, 'terms' => collect(range(10, 36))
        ->mapWithKeys(static fn (int $number): array => ["term {$number}" => ['translation' => "Begriff {$number}", 'meaning' => null]])->all()]);

    $this->getJson("{$this->url}?page=2")->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.term', 'term 35')
        ->assertJsonPath('meta', ['current_page' => 2, 'last_page' => 2, 'per_page' => 25, 'total' => 27]);
    $this->getJson("{$this->url}?page=9223372036854775807")->assertUnprocessable();
});

test('a member adds an entry with several meanings, but only one per term and language', function (): void {
    $senses = [['translation' => 'Knolle', 'meaning' => 'Kefir culture'], ['translation' => 'Korn', 'meaning' => 'Cereal']];

    $this->postJson($this->url, glossaryInput(['term' => '  Grain ', 'senses' => $senses]))->assertCreated()
        ->assertJsonPath('data.term', 'Grain')
        ->assertJsonPath('data.origin', 'user')
        ->assertJsonPath('data.senses', $senses);
    $this->postJson($this->url, glossaryInput(['term' => 'GRAIN']))->assertUnprocessable()->assertJsonValidationErrors('term');
    $this->postJson($this->url, glossaryInput(['term' => 'Grain', 'target_language' => language_token('ja')]))->assertCreated();

    expect(TranslationGlossaryEntry::query()->count())->toBe(2);
});

test('an edited generated entry becomes the member\'s own, and the generated answer stays untouched', function (): void {
    $glossary = TranslationGlossary::factory()->create(['project_id' => $this->project->id]);

    $this->putJson($this->url, glossaryInput(['original_term' => 'workspace', 'term' => 'workspace']))->assertOk()->assertJsonPath('data.origin', 'user');
    expect(listedGlossary())->toBe([['workspace', 'de', 'user', ['Teambereich']]]);

    $this->putJson($this->url, glossaryInput(['original_term' => 'workspace', 'term' => 'Team space']))->assertOk();
    expect(listedGlossary())->toBe([['Team space', 'de', 'user', ['Teambereich']]])
        ->and($glossary->refresh()->terms)->toBe(['workspace' => ['translation' => 'Arbeitsbereich', 'meaning' => 'shared area of a team']]);
});

test('an entry cannot take the term of another own entry', function (): void {
    TranslationGlossaryEntry::factory()->create(['project_id' => $this->project->id, 'term' => 'Workspace']);
    TranslationGlossaryEntry::factory()->create(['project_id' => $this->project->id, 'term' => 'Board']);

    $this->putJson($this->url, glossaryInput(['original_term' => 'Board', 'term' => 'workspace']))->assertUnprocessable()->assertJsonValidationErrors('term');

    expect(array_column(listedGlossary(), 0))->toBe(['Board', 'Workspace']);
});

test('a deleted entry is gone, also when it replaced a generated one, and can be added again', function (): void {
    TranslationGlossary::factory()->create(['project_id' => $this->project->id]);
    TranslationGlossaryEntry::factory()->create(['project_id' => $this->project->id, 'term' => 'Workspace']);
    TranslationGlossaryEntry::factory()->create(['project_id' => $this->project->id, 'term' => 'Board']);
    $delete = fn (string $term) => $this->deleteJson($this->url.'?'.http_build_query(['source_language' => language_token('en'), 'target_language' => language_token('de'), 'term' => $term]));

    $delete('Workspace')->assertNoContent();
    $delete('Board')->assertNoContent();
    expect(listedGlossary())->toBe([])
        ->and(TranslationGlossaryEntry::query()->sole()->senses)->toBeNull();
    $delete('Workspace')->assertNotFound();
    $this->putJson($this->url, glossaryInput(['original_term' => 'Workspace']))->assertNotFound();

    $this->postJson($this->url, glossaryInput())->assertCreated();
    expect(listedGlossary())->toBe([['Workspace', 'de', 'user', ['Teambereich']]]);
});

test('unclear or unusable input is refused', function (array $changes, string $field): void {
    $this->postJson($this->url, glossaryInput(array_map(static fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $changes)))
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(TranslationGlossaryEntry::query()->count())->toBe(0);
})->with([
    'no term' => [['term' => ' '], 'term'],
    'only punctuation' => [['term' => '...'], 'term'],
    'no translation' => [['senses' => []], 'senses'],
    'a second meaning without a hint' => [['senses' => [['translation' => 'Knolle', 'meaning' => 'Kefir'], ['translation' => 'Korn', 'meaning' => '']]], 'senses.1.meaning'],
    'the same hint twice' => [['senses' => [['translation' => 'Knolle', 'meaning' => 'Kefir'], ['translation' => 'Korn', 'meaning' => 'kefir']]], 'senses.1.meaning'],
    'the same translation twice' => [['senses' => [['translation' => 'Korn', 'meaning' => 'Kefir'], ['translation' => 'korn', 'meaning' => 'Cereal']]], 'senses.1.translation'],
    'a language outside the project' => [['target_language' => fn (): string => language_token('fr')], 'target_language'],
    'equal languages' => [['target_language' => fn (): string => language_token('en')], 'target_language'],
]);

test('other teams and API tokens cannot change the glossary', function (): void {
    $token = $this->user->createToken('script')->plainTextToken;
    $this->actingAs(User::factory()->create());
    $this->getJson($this->url)->assertForbidden();
    $this->postJson($this->url, glossaryInput())->assertForbidden();

    app('auth')->forgetGuards();
    $this->withToken($token)->getJson($this->url)->assertOk();
    $this->withToken($token)->postJson($this->url, glossaryInput())->assertForbidden();
});
