<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Exceptions\SourceKeyLimitReachedException;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\ProjectTranslationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/*
 * SQLite already compares keys exactly, so the default test database cannot reproduce collation bugs.
 * Run this file against an empty MySQL database as well:
 * DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=testing php artisan test tests/Feature/Translations/ExactTranslationKeysTest.php
 */

const LOOKALIKE_KEYS = ['Pause', 'pause', 'cafe', 'café', 'title', 'title ', '10', '1e1'];

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->users()->attach($this->user, ['role' => 'admin']);
    $this->project = Project::factory()->for($this->team)->create();
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData('en', ['de'], [], '', ''));
    $this->api = "/api/projects/{$this->project->public_id}";
    $this->withToken($this->user->createToken('cli', ['*'])->plainTextToken);
});

/** @return array<array-key, string> */
function exactSourceValues(Project $project): array
{
    return app(TranslationValueRepository::class)->getLatestValuesForProjectLanguage($project, 'en');
}

function storeExactKey(Project $project, string $key): TranslationKey
{
    $translationKey = TranslationKey::factory()->for($project)->create(['key' => $key, 'context' => null]);
    TranslationValue::factory()->for($translationKey)->forLanguage('en')
        ->create(['translation_value' => "old {$key}|", 'version' => 1, 'is_ai_translation' => false]);

    return $translationKey;
}

/** @return array<array-key, string> */
function valuesFor(string $prefix): array
{
    return array_combine(LOOKALIKE_KEYS, array_map(static fn (string $key): string => "{$prefix} {$key}|", LOOKALIKE_KEYS));
}

test('initial import stores lookalike keys with their own values, in one batch and across batches', function () {
    $import = fn (array $keys) => $this->postJson("{$this->api}/translations/initial-import", [
        'source_language' => 'en',
        'entries' => array_map(static fn (string $key): array => [
            'translationKey' => $key, 'sourceValue' => "new {$key}|", 'translations' => ['de' => "neu {$key}|"],
        ], $keys),
    ]);

    $import(['Message'])->assertOk()->assertJsonPath('data.accepted_keys', 1);
    $import(['message', ...LOOKALIKE_KEYS])->assertOk()
        ->assertJsonPath('data.accepted_keys', 1 + count(LOOKALIKE_KEYS))
        ->assertJsonPath('data.skipped_keys', 0);
    $import(LOOKALIKE_KEYS)->assertOk()->assertJsonPath('data.skipped_keys', count(LOOKALIKE_KEYS));

    expect(exactSourceValues($this->project))
        ->toEqualCanonicalizing(valuesFor('new') + ['Message' => 'new Message|', 'message' => 'new message|']);
});

test('push creates and updates only the exactly matching key', function (bool $cli) {
    storeExactKey($this->project, 'Pause');
    if (! $cli) {
        $this->withoutToken()->actingAs($this->user);
    }
    $push = fn (string $prefix, array $keys) => $this->postJson("{$this->api}/translation-keys", [
        'entries' => array_map(static fn (string $key): array => [
            'translationKey' => $key, 'sourceValue' => "{$prefix} {$key}|", 'sourceLanguage' => 'en',
        ], $keys),
    ])->assertOk();

    $push('new', array_slice(LOOKALIKE_KEYS, 1));
    expect(exactSourceValues($this->project))->toEqual(['Pause' => 'old Pause|'] + valuesFor('new'));

    $push('newer', ['pause', 'title ']);
    expect(exactSourceValues($this->project))
        ->toEqual(['Pause' => 'old Pause|', 'pause' => 'newer pause|', 'title ' => 'newer title |'] + valuesFor('new'));
})->with(['token' => true, 'session' => false]);

test('a sync run creates and updates only the exactly matching key', function () {
    storeExactKey($this->project, 'Pause');
    storeExactKey($this->project, 'title');
    $sync = fn (string $prefix, array $keys) => $this->postJson(
        "/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translation-sync-runs",
        ['source_language' => 'en', 'keys' => array_map(static fn (string $key): array => [
            'key' => $key, 'default_value' => "{$prefix} {$key}|",
        ], $keys)],
    )->assertAccepted();

    $sync('new', array_values(array_diff(LOOKALIKE_KEYS, ['Pause', 'title'])));
    expect(exactSourceValues($this->project))
        ->toEqual(['Pause' => 'old Pause|', 'title' => 'old title|'] + valuesFor('new'));

    $sync('newer', LOOKALIKE_KEYS);
    expect(exactSourceValues($this->project))->toEqual(valuesFor('newer'));
});

test('MCP upserts keep the exact key', function () {
    storeExactKey($this->project, 'title');

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'upsert_translation_keys',
        'arguments' => ['project_id' => $this->project->public_id, 'keys' => [
            ['key' => 'title ', 'value' => 'Spaced'], ['key' => 'Title', 'value' => 'Upper'],
        ]],
    ]], ['Accept' => 'application/json, text/event-stream'])->assertOk()->assertJsonPath('result.isError', false);

    expect(exactSourceValues($this->project))
        ->toEqual(['title' => 'old title|', 'title ' => 'Spaced', 'Title' => 'Upper']);
});

test('the catalog import command stores lookalike keys separately', function () {
    storeExactKey($this->project, 'Pause');
    $file = tempnam(sys_get_temp_dir(), 'catalog');
    file_put_contents($file, json_encode(['schemaVersion' => 1, 'sourceLanguage' => 'en', 'catalogs' => [
        'en' => ['Pause' => 'old Pause|'] + valuesFor('new'),
    ]]));

    try {
        $this->artisan('translations:import-catalogs', ['project' => $this->project->public_id, 'file' => $file])
            ->assertSuccessful();
    } finally {
        unlink($file);
    }

    expect(exactSourceValues($this->project))->toEqual(['Pause' => 'old Pause|'] + valuesFor('new'));
});

test('lookup, translation and removal act on the exact key only', function () {
    $ids = [];
    foreach (LOOKALIKE_KEYS as $key) {
        $ids[$key] = storeExactKey($this->project, $key)->id;
    }
    $translations = app(ProjectTranslationService::class);

    foreach ($ids as $key => $id) {
        expect($translations->key($this->project, null, (string) $key)->id)->toBe($id);
    }

    $this->postJson("{$this->api}/translation-keys/translate", ['keys' => ['pause', 'title ']])
        ->assertOk()->assertJsonPath('data.queued_keys', 2);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn ($job): bool => $job->translationKeyIds === [$ids['pause'], $ids['title ']]);

    $this->deleteJson("{$this->api}/translation-keys", ['key' => 'PAUSE'])->assertNotFound();
    $this->deleteJson("{$this->api}/translation-keys", ['key' => 'pause'])->assertOk();
    $this->deleteJson("{$this->api}/translation-keys", ['key' => 'title '])->assertOk();

    expect(array_values(array_diff($ids, $this->project->translationKeys()->pluck('id')->all())))
        ->toEqualCanonicalizing([$ids['pause'], $ids['title ']]);
});

test('the source key limit counts lookalike keys as new keys', function () {
    storeExactKey($this->project, 'Pause');
    $billing = Mockery::mock(TeamBilling::class)->makePartial();
    $billing->shouldReceive('enabled')->andReturn(true);
    $billing->shouldReceive('sourceKeyLimit')->andReturn(2);

    expect($billing->withSourceKeyCapacity($this->project, ['Pause', 'PAUSE'], fn (): bool => true))->toBeTrue();
    expect(fn () => $billing->withSourceKeyCapacity($this->project, ['pause', 'Pause '], fn (): bool => true))
        ->toThrow(SourceKeyLimitReachedException::class);
});

test('dashboard search stays case-insensitive', function () {
    foreach (['Pause', 'pause', 'other'] as $key) {
        $translationKey = TranslationKey::factory()->for($this->project)->create(['key' => $key]);
        $source = TranslationValue::factory()->for($translationKey)->forLanguage('en')->create(['translation_value' => 'x']);
        $target = TranslationValue::factory()->for($translationKey)->forLanguage('de')->create(['translation_value' => 'y']);
        TranslationQaFinding::query()->create([
            'project_id' => $this->project->id,
            'translation_key_id' => $translationKey->id,
            'language_code' => $target->language_code,
            'source_value_id' => $source->id,
            'target_value_id' => $target->id,
            'fingerprint' => sha1($key),
            'check_type' => TranslationQaCheck::cases()[0],
            'severity' => TranslationQaSeverity::Error,
            'confidence' => TranslationQaConfidence::cases()[0],
            'repairable' => false,
            'is_notifiable' => false,
        ]);
    }

    $found = app(ProjectTranslationService::class)->search($this->project, 'PAUSE', 10);

    expect($found->pluck('key')->all())->toBe(['Pause', 'pause']);

    $this->withoutToken()->actingAs($this->user)->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/qa-findings/retranslate", [
        'severity' => 'error', 'search' => 'PAUSE',
    ])->assertSuccessful();
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, fn ($job): bool => collect($job->translationKeyIds)->sort()->values()->all() === $found->pluck('id')->sort()->values()->all());
});
