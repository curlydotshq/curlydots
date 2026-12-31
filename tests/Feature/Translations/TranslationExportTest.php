<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\Exports\SandboxExportFunctionService;
use App\Modules\Translations\Services\Exports\TranslationExportService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Yaml\Yaml;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function seedProjectSettings(Project $project, array $overrides = []): void
{
    $defaults = [
        ProjectSettingKey::DefaultLanguage->value => 'en',
        ProjectSettingKey::TranslatedLanguages->value => json_encode(['fr'], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TargetLanguageRules->value => json_encode([], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TranslationRules->value => 'Rules',
        ProjectSettingKey::TranslationContext->value => 'Context',
        ProjectSettingKey::CdnOutputFormat->value => 'json',
        ProjectSettingKey::CdnOutputTransformer->value => '',
    ];

    foreach (array_merge($defaults, $overrides) as $key => $value) {
        ProjectSetting::factory()->for($project)->setting($key, (string) $value)->create();
    }
}

test('export writes sorted json using latest values and overwrites existing file', function () {
    Storage::fake();

    $project = Project::factory()->create();

    seedProjectSettings($project, [
        ProjectSettingKey::TranslatedLanguages->value => json_encode(['de'], JSON_THROW_ON_ERROR),
        ProjectSettingKey::CdnOutputFormat->value => 'json',
    ]);

    $keyB = TranslationKey::factory()->for($project)->create(['key' => 'b.key']);
    $keyA = TranslationKey::factory()->for($project)->create(['key' => 'a.key']);

    TranslationValue::factory()->for($keyB)->forLanguage('en')->version(0)->create([
        'translation_value' => 'Old',
    ]);
    TranslationValue::factory()->for($keyB)->forLanguage('en')->version(1)->create([
        'translation_value' => 'Bravo',
    ]);
    TranslationValue::factory()->for($keyA)->forLanguage('en')->version(0)->create([
        'translation_value' => 'Alpha',
    ]);

    $path = sprintf('projects/%s/en.json', $project->public_id);
    Storage::put($path, 'stale');

    app(TranslationExportService::class)->export($project, 'en');

    Storage::assertExists($path);
    $payload = Storage::get($path);

    $expected = json_encode([
        'a.key' => 'Alpha',
        'b.key' => 'Bravo',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($payload)->toBe($expected);
});

test('export writes yaml using project format settings', function () {
    Storage::fake();

    $project = Project::factory()->create();

    seedProjectSettings($project, [
        ProjectSettingKey::TranslatedLanguages->value => json_encode(['fr'], JSON_THROW_ON_ERROR),
        ProjectSettingKey::CdnOutputFormat->value => 'yaml',
    ]);

    $keyB = TranslationKey::factory()->for($project)->create(['key' => 'b.key']);
    $keyA = TranslationKey::factory()->for($project)->create(['key' => 'a.key']);

    TranslationValue::factory()->for($keyB)->forLanguage('fr')->version(0)->create([
        'translation_value' => 'Bonjour',
    ]);
    TranslationValue::factory()->for($keyA)->forLanguage('fr')->version(0)->create([
        'translation_value' => 'Salut',
    ]);

    app(TranslationExportService::class)->export($project, 'fr');

    $path = sprintf('projects/%s/fr.yaml', $project->public_id);
    Storage::assertExists($path);

    $payload = Storage::get($path);
    $expected = Yaml::dump([
        'a.key' => 'Salut',
        'b.key' => 'Bonjour',
    ], 2, 2);

    expect($payload)->toBe($expected);
});

test('export uses custom output transformer when configured', function () {
    Storage::fake();

    $project = Project::factory()->create();

    seedProjectSettings($project, [
        ProjectSettingKey::TranslatedLanguages->value => json_encode(['en'], JSON_THROW_ON_ERROR),
        ProjectSettingKey::CdnOutputFormat->value => 'yaml',
        ProjectSettingKey::CdnOutputTransformer->value => <<<'TS'
function getOutputFiles(
  translationData: Record<string, string>,
  outputLanguage: string,
): { filename: string; content: string }[] {
  return [
    {
      filename: `translations/${outputLanguage}.json`,
      content: JSON.stringify(translationData),
    },
  ];
}
TS,
    ]);

    $keyB = TranslationKey::factory()->for($project)->create(['key' => 'b.key']);
    $keyA = TranslationKey::factory()->for($project)->create(['key' => 'a.key']);

    TranslationValue::factory()->for($keyB)->forLanguage('en')->version(0)->create([
        'translation_value' => 'Bravo',
    ]);
    TranslationValue::factory()->for($keyA)->forLanguage('en')->version(0)->create([
        'translation_value' => 'Alpha',
    ]);

    $this->mock(SandboxExportFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->withArgs(function (string $transformerCode, array $translations, string $outputLanguage): bool {
            expect($transformerCode)->toContain('function getOutputFiles');
            expect($translations)->toBe([
                'a.key' => 'Alpha',
                'b.key' => 'Bravo',
            ]);
            expect($outputLanguage)->toBe('en');

            return true;
        })
        ->andReturn([
            [
                'filename' => 'translations/en.json',
                'content' => '{"a.key":"Alpha","b.key":"Bravo"}',
            ],
        ]);

    app(TranslationExportService::class)->export($project, 'en');

    Storage::assertExists(sprintf('projects/%s/translations/en.json', $project->public_id));
    Storage::assertMissing(sprintf('projects/%s/en.yaml', $project->public_id));
    expect(Storage::get(sprintf('projects/%s/translations/en.json', $project->public_id)))
        ->toBe('{"a.key":"Alpha","b.key":"Bravo"}');
});

test('export fails hard when custom output transformer fails', function () {
    Storage::fake();

    $project = Project::factory()->create();

    seedProjectSettings($project, [
        ProjectSettingKey::TranslatedLanguages->value => json_encode(['en'], JSON_THROW_ON_ERROR),
        ProjectSettingKey::CdnOutputTransformer->value => <<<'TS'
function getOutputFiles(
  translationData: Record<string, string>,
  outputLanguage: string,
): { filename: string; content: string }[] {
  return [];
}
TS,
    ]);

    TranslationKey::factory()->for($project)->create(['key' => 'a.key']);

    $this->mock(SandboxExportFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andThrow(new RuntimeException('CDN output transformer execution failed: boom.'));

    expect(fn () => app(TranslationExportService::class)->export($project, 'en'))
        ->toThrow(RuntimeException::class, 'CDN output transformer execution failed: boom.');
});
