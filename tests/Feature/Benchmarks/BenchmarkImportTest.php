<?php

use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Benchmarks\BenchmarkFixtures;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function importCase(string $id, array $overrides = []): array
{
    return [
        'id' => $id,
        'source_language' => 'en',
        'target_language' => 'de',
        'source' => 'The invoice could not be sent.',
        'references' => ['Die Rechnung konnte nicht gesendet werden.'],
        'domain' => 'billing',
        'split' => 'test',
        ...$overrides,
    ];
}

test('json import creates a dataset and preserves ids, provenance and per-case metadata', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();

    $payload = [
        'dataset' => [
            'name' => 'Public sample',
            'source_url' => 'https://example.org/dataset',
            'license' => 'CC-BY-4.0',
            'provenance' => 'Sampled from example corpus.',
        ],
        'cases' => [
            importCase('doc-1:seg-1', [
                'formality' => 'formal',
                'context' => 'Shown after checkout.',
                'code_context' => "toast.error(t('invoice.failed'))",
                'references' => [
                    ['text' => 'Die Rechnung konnte nicht versendet werden.', 'status' => 'human_verified', 'provenance' => 'Professional translator'],
                    'Die Rechnung konnte nicht gesendet werden.',
                ],
                'metadata' => ['document' => 'doc-1', 'source' => 'example corpus', 'license' => 'CC-BY-4.0'],
            ]),
            importCase('doc-1:seg-2', ['source_language' => 'de', 'target_language' => 'en', 'source' => 'Gespeichert.', 'references' => ['Saved.'], 'split' => 'dev']),
        ],
    ];

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/benchmarks/datasets/import", [
        'format' => 'json',
        'content' => json_encode($payload, JSON_THROW_ON_ERROR),
    ]);

    $response->assertCreated();
    $response->assertJsonPath('data.name', 'Public sample');
    $response->assertJsonPath('data.license', 'CC-BY-4.0');
    $response->assertJsonPath('data.source_url', 'https://example.org/dataset');
    $response->assertJsonPath('data.version', 1);
    $response->assertJsonPath('data.case_count', 2);
    $response->assertJsonPath('data.reference_status', 'mixed');

    $case = BenchmarkCase::query()->where('external_id', 'doc-1:seg-1')->firstOrFail();
    expect($case->formality)->toBe('formal');
    expect($case->code_context)->toBe("toast.error(t('invoice.failed'))");
    expect($case->metadata)->toBe(['document' => 'doc-1', 'source' => 'example corpus', 'license' => 'CC-BY-4.0']);
    expect($case->references[0]['status'])->toBe('human_verified');
    expect($case->references[0]['origin'])->toBe('import');
    expect($case->references[0]['provenance'])->toBe('Professional translator');
    expect($case->references[1]['status'])->toBe('unverified');
    expect(BenchmarkCase::query()->where('external_id', 'doc-1:seg-2')->value('split'))->toBe('dev');
});

test('jsonl upload is imported with format inferred from the file name', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();

    $lines = implode("\n", [
        json_encode(importCase('line-1'), JSON_THROW_ON_ERROR),
        '',
        json_encode(importCase('line-2', ['source_language' => 'de', 'target_language' => 'en', 'source' => 'Hallo', 'references' => ['Hello']]), JSON_THROW_ON_ERROR),
    ]);

    $response = $this->actingAs($user, 'sanctum')->post("/api/teams/{$team->slug}/benchmarks/datasets/import", [
        'name' => 'JSONL upload',
        'file' => UploadedFile::fake()->createWithContent('cases.jsonl', $lines),
    ], ['Accept' => 'application/json']);

    $response->assertCreated()->assertJsonPath('data.case_count', 2)->assertJsonPath('data.name', 'JSONL upload');
    expect(BenchmarkCase::query()->pluck('external_id')->sort()->values()->all())->toBe(['line-1', 'line-2']);
});

test('invalid imports are rejected atomically without partial writes', function (array $cases, string $errorKey) {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/benchmarks/datasets/import", [
        'name' => 'Broken',
        'format' => 'json',
        'content' => json_encode($cases, JSON_THROW_ON_ERROR),
    ]);

    $response->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
    expect(BenchmarkDataset::query()->count())->toBe(0);
    expect(BenchmarkCase::query()->count())->toBe(0);
})->with([
    'same language pair' => [[importCase('ok-1'), importCase('bad', ['target_language' => 'en', 'source_language' => 'en'])], 'cases.1.target_language'],
    'unsupported language' => [[importCase('ok-1'), importCase('bad', ['target_language' => 'fr'])], 'cases.1.target_language'],
    'missing references' => [[importCase('ok-1'), importCase('bad', ['references' => []])], 'cases.1.references'],
    'blank reference' => [[importCase('ok-1'), importCase('bad', ['references' => ['   ']])], 'cases.1.references.0'],
    'empty source' => [[importCase('ok-1'), importCase('bad', ['source' => '  '])], 'cases.1.source'],
    'duplicate ids' => [[importCase('dup'), importCase('dup')], 'cases.1.id'],
    'invalid split' => [[importCase('ok-1'), importCase('bad', ['split' => 'train'])], 'cases.1.split'],
    'nested metadata' => [[importCase('ok-1'), importCase('bad', ['metadata' => ['nested' => ['x' => 1]]])], 'cases.1.metadata'],
    'too long plain reference' => [[importCase('ok-1'), importCase('bad', ['references' => [str_repeat('a', 10001)]])], 'cases.1.references.0'],
    'too long object reference' => [[importCase('ok-1'), importCase('bad', ['references' => [['text' => str_repeat('a', 10001)]]])], 'cases.1.references.0.text'],
]);

test('embedded dataset metadata is validated after merging form fields', function (array $datasetMeta, array $form, string $errorKey) {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/benchmarks/datasets/import", [
        'format' => 'json',
        'content' => json_encode(['dataset' => $datasetMeta, 'cases' => [importCase('meta-1')]], JSON_THROW_ON_ERROR),
        ...$form,
    ]);

    $response->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
    expect(BenchmarkDataset::query()->count())->toBe(0);
    expect(BenchmarkCase::query()->count())->toBe(0);
})->with([
    'name too long in file' => [['name' => str_repeat('n', 121)], [], 'name'],
    'missing name everywhere' => [['license' => 'MIT'], [], 'name'],
    'non http source url in file' => [['name' => 'Ok', 'source_url' => 'ftp://example.org/corpus'], [], 'source_url'],
    'license too long in file' => [['name' => 'Ok', 'license' => str_repeat('l', 192)], [], 'license'],
    'provenance not a string' => [['name' => 'Ok', 'provenance' => ['nested' => true]], [], 'provenance'],
    'dataset entry is a list' => [['a', 'b'], ['name' => 'Ok'], 'dataset'],
]);

test('form fields override embedded dataset metadata before validation', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/benchmarks/datasets/import", [
        'format' => 'json',
        'content' => json_encode(['dataset' => ['name' => str_repeat('n', 200), 'license' => 'CC0-1.0'], 'cases' => [importCase('meta-1')]], JSON_THROW_ON_ERROR),
        'name' => 'Form name wins',
    ]);

    $response->assertCreated()->assertJsonPath('data.name', 'Form name wins')->assertJsonPath('data.license', 'CC0-1.0');
});

test('unknown formats, malformed payloads and oversized payloads are rejected', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $url = "/api/teams/{$team->slug}/benchmarks/datasets/import";
    $this->actingAs($user, 'sanctum');

    $this->post($url, [
        'name' => 'CSV',
        'file' => UploadedFile::fake()->createWithContent('cases.csv', 'id,source'),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['format']);

    $this->postJson($url, ['name' => 'X', 'format' => 'xml', 'content' => '<cases/>'])
        ->assertUnprocessable()->assertJsonValidationErrors(['format']);

    $this->postJson($url, ['name' => 'X', 'format' => 'json', 'content' => '{"cases": [}'])
        ->assertUnprocessable()->assertJsonValidationErrors(['content']);

    $this->postJson($url, ['name' => 'X', 'format' => 'jsonl', 'content' => json_encode(importCase('a'))."\n{not json}"])
        ->assertUnprocessable()->assertJsonValidationErrors(['content.line_2']);

    $this->postJson($url, ['name' => 'X', 'format' => 'json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['content']);

    config(['benchmarks.import_max_bytes' => 200]);
    $this->postJson($url, ['name' => 'X', 'format' => 'json', 'content' => json_encode([importCase('a'), importCase('b')])])
        ->assertUnprocessable()->assertJsonValidationErrors(['content']);

    config(['benchmarks.import_max_bytes' => 2 * 1024 * 1024, 'benchmarks.import_max_cases' => 1]);
    $this->postJson($url, ['name' => 'X', 'format' => 'json', 'content' => json_encode([importCase('a'), importCase('b')])])
        ->assertUnprocessable()->assertJsonValidationErrors(['content']);

    expect(BenchmarkDataset::query()->count())->toBe(0);
});

test('importing into an existing dataset appends cases, bumps the version and never overwrites', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $existing = BenchmarkCase::factory()->forDataset($dataset)->create(['external_id' => 'existing-1']);
    $url = "/api/teams/{$team->slug}/benchmarks/datasets/{$dataset->public_id}/import";
    $this->actingAs($user, 'sanctum');

    $this->postJson($url, [
        'format' => 'json',
        'content' => json_encode([importCase('new-1'), importCase('existing-1', ['source' => 'Overwrite attempt'])]),
    ])->assertUnprocessable()->assertJsonValidationErrors(['cases.1.id']);

    expect($dataset->fresh()->version)->toBe(1);
    expect($existing->fresh()->source_text)->toBe($existing->source_text);
    expect($dataset->cases()->count())->toBe(1);

    $this->postJson($url, ['format' => 'jsonl', 'content' => json_encode(importCase('new-1'))])
        ->assertCreated()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.case_count', 2);

    expect(BenchmarkCase::query()->where('external_id', 'new-1')->value('added_in_version'))->toBe(2);
    expect(collect($dataset->fresh()->changelog)->pluck('change')->all())->toBe(['created', 'cases_added']);
});

test('manual cases and reference verification bump the dataset version', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $base = "/api/teams/{$team->slug}/benchmarks/datasets/{$dataset->public_id}";
    $this->actingAs($user, 'sanctum');

    $this->postJson("{$base}/cases", [
        'id' => 'manual-1',
        'source_language' => 'EN',
        'target_language' => 'en',
        'source' => 'Hello',
        'references' => ['Hallo'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['target_language']);

    $created = $this->postJson("{$base}/cases", [
        'id' => 'manual-1',
        'source_language' => 'en',
        'target_language' => 'de',
        'source' => 'Hello',
        'references' => ['Hallo', ''],
        'split' => 'dev',
    ]);

    $created->assertCreated()->assertJsonPath('data.added_in_version', 2)->assertJsonPath('data.references.0.status', 'unverified');
    expect($created->json('data.references'))->toHaveCount(1);
    expect($created->json('data.references.0.text'))->toBe('Hallo');

    $this->postJson("{$base}/cases", [
        'id' => 'manual-1', 'source_language' => 'en', 'target_language' => 'de', 'source' => 'Hi', 'references' => ['Hi'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['id']);

    $referenceId = $created->json('data.references.0.id');
    $verified = $this->postJson("{$base}/cases/{$created->json('data.id')}/references/{$referenceId}/verify", ['expected_text' => 'Hallo']);

    $verified->assertOk()
        ->assertJsonPath('data.references.0.status', 'human_verified')
        ->assertJsonPath('data.references.0.approved_by_user_id', $user->public_id);
    expect($dataset->fresh()->version)->toBe(3);

    $this->postJson("{$base}/cases/{$created->json('data.id')}/references/{$referenceId}/verify", ['expected_text' => 'Hallo'])->assertOk();
    expect($dataset->fresh()->version)->toBe(3);
});

test('case ids are unique case-insensitively within imports, against existing cases and for manual cases', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $this->actingAs($user, 'sanctum');

    $this->postJson("/api/teams/{$team->slug}/benchmarks/datasets/import", [
        'name' => 'Case folding',
        'format' => 'json',
        'content' => json_encode([importCase('Case-1'), importCase('case-1')], JSON_THROW_ON_ERROR),
    ])->assertUnprocessable()->assertJsonValidationErrors(['cases.1.id' => 'case-insensitively']);
    expect(BenchmarkDataset::query()->count())->toBe(0);

    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->create(['external_id' => 'case-1']);

    $this->postJson("/api/teams/{$team->slug}/benchmarks/datasets/{$dataset->public_id}/import", [
        'format' => 'jsonl',
        'content' => implode("\n", [json_encode(importCase('fresh-2')), json_encode(importCase('CASE-1'))]),
    ])->assertUnprocessable()->assertJsonValidationErrors(['cases.1.id' => 'conflicts with existing case "case-1"']);

    $this->postJson("/api/teams/{$team->slug}/benchmarks/datasets/{$dataset->public_id}/cases", [
        'id' => 'Case-1',
        'source_language' => 'en',
        'target_language' => 'de',
        'source' => 'Hello',
        'references' => ['Hallo'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['id' => 'case-insensitively']);

    expect($dataset->cases()->pluck('external_id')->all())->toBe(['case-1']);
    expect($dataset->fresh()->version)->toBe(1);

    $this->postJson("/api/teams/{$team->slug}/benchmarks/datasets/{$dataset->public_id}/import", [
        'format' => 'json',
        'content' => json_encode([importCase('Mixed-Case-ID')], JSON_THROW_ON_ERROR),
    ])->assertCreated();

    expect(BenchmarkCase::query()->where('external_id', 'Mixed-Case-ID')->exists())->toBeTrue();
});

test('manual cases drop blank references but still reject invalid or missing ones', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $url = "/api/teams/{$team->slug}/benchmarks/datasets/{$dataset->public_id}/cases";
    $payload = ['source_language' => 'en', 'target_language' => 'de', 'source' => 'Hello'];
    $this->actingAs($user, 'sanctum');

    $this->postJson($url, [...$payload, 'id' => 'blank-mix', 'references' => [null, '  ', 'Hallo', '']])
        ->assertCreated()
        ->assertJsonCount(1, 'data.references')
        ->assertJsonPath('data.references.0.text', 'Hallo');

    $this->postJson($url, [...$payload, 'id' => 'only-blank', 'references' => ['', null, '   ']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['references']);

    $this->postJson($url, [...$payload, 'id' => 'non-string', 'references' => ['Hallo', ['nested']]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['references.1']);

    $this->postJson($url, [...$payload, 'id' => 'too-long', 'references' => [str_repeat('a', 10001)]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['references.0']);

    expect($dataset->cases()->pluck('external_id')->all())->toBe(['blank-mix']);
    expect($dataset->fresh()->version)->toBe(2);
});
