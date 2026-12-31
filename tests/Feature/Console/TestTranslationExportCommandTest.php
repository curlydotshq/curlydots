<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\Team;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\Exports\SandboxExportFunctionService;
use App\Modules\Translations\Services\Exports\TranslationExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function console_seed_project_settings(Project $project, array $overrides = []): void
{
    $defaults = [
        ProjectSettingKey::DefaultLanguage->value => language_token('en'),
        ProjectSettingKey::TranslatedLanguages->value => json_encode([language_token('de')], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TargetLanguageRules->value => json_encode([], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TranslationRules->value => 'Rules',
        ProjectSettingKey::TranslationContext->value => 'Context',
        ProjectSettingKey::CdnOutputFormat->value => 'json',
        ProjectSettingKey::CdnOutputTransformer->value => '',
    ];

    foreach (array_merge($defaults, $overrides) as $key => $value) {
        ProjectSetting::factory()
            ->for($project)
            ->setting($key, (string) $value)
            ->create();
    }
}

function console_seed_translation(Project $project, string $key, string $language, string $value): void
{
    $translationKey = TranslationKey::query()->firstOrCreate(
        [
            'project_id' => $project->id,
            'key' => $key,
        ],
        [
            'context' => null,
        ],
    );

    TranslationValue::factory()
        ->for($translationKey)
        ->forLanguage($language)
        ->version(0)
        ->create(['translation_value' => $value]);
}

test('command exports all configured languages by default', function (): void {
    Storage::fake();

    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'project-a',
    ]);

    console_seed_project_settings($project);
    console_seed_translation($project, 'greeting.hello', language_token('en'), 'Hello');
    console_seed_translation($project, 'greeting.hello', language_token('de'), 'Hallo');

    $this->artisan('translations:test-export', [
        'team' => 'team-a',
        'project' => 'project-a',
    ])
        ->expectsOutputToContain('cdn_output_format: json')
        ->expectsOutputToContain('custom transformer: inactive (fallback to cdn_output_format)')
        ->expectsOutputToContain('configured languages: {"l":"en","f":null}, {"l":"de","f":null}')
        ->expectsOutputToContain('Exporting {"l":"en","f":null}...')
        ->expectsOutputToContain(sprintf('projects/%s/en.json', $project->public_id))
        ->expectsOutputToContain('Exporting {"l":"de","f":null}...')
        ->expectsOutputToContain(sprintf('projects/%s/de.json', $project->public_id))
        ->expectsOutputToContain('Completed: 2 language(s), 2 file(s) written')
        ->assertSuccessful();

    Storage::assertExists(sprintf('projects/%s/en.json', $project->public_id));
    Storage::assertExists(sprintf('projects/%s/de.json', $project->public_id));
});

test('command exports only selected language when option is provided', function (): void {
    Storage::fake();

    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'project-a',
    ]);

    console_seed_project_settings($project);
    console_seed_translation($project, 'greeting.hello', language_token('en'), 'Hello');
    console_seed_translation($project, 'greeting.hello', language_token('de'), 'Hallo');

    $this->artisan('translations:test-export', [
        'team' => 'team-a',
        'project' => 'project-a',
        '--language' => language_token('de'),
    ])
        ->expectsOutputToContain('Exporting {"l":"de","f":null}...')
        ->expectsOutputToContain(sprintf('projects/%s/de.json', $project->public_id))
        ->expectsOutputToContain('Completed: 1 language(s), 1 file(s) written')
        ->assertSuccessful();

    Storage::assertExists(sprintf('projects/%s/de.json', $project->public_id));
    Storage::assertMissing(sprintf('projects/%s/en.json', $project->public_id));
});

test('command fails when team does not exist', function (): void {
    $this->artisan('translations:test-export', [
        'team' => 'missing-team',
        'project' => 'project-a',
    ])
        ->expectsOutputToContain('Team not found for slug "missing-team".')
        ->assertFailed();
});

test('command fails when project does not belong to the team', function (): void {
    $team = Team::factory()->create(['slug' => 'team-a']);
    $otherTeam = Team::factory()->create(['slug' => 'team-b']);
    Project::factory()->create([
        'team_id' => $otherTeam->id,
        'slug' => 'project-a',
    ]);

    $this->artisan('translations:test-export', [
        'team' => $team->slug,
        'project' => 'project-a',
    ])
        ->expectsOutputToContain('Project "project-a" not found in team "team-a".')
        ->assertFailed();
});

test('command fails fast when export throws', function (): void {
    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'project-a',
    ]);

    console_seed_project_settings($project);

    $this->mock(TranslationExportService::class)
        ->shouldReceive('export')
        ->once()
        ->andThrow(new RuntimeException('Boom.'));

    $this->artisan('translations:test-export', [
        'team' => $team->slug,
        'project' => $project->slug,
    ])
        ->expectsOutputToContain(sprintf('FAILED %s: Boom.', language_token('en')))
        ->assertFailed();
});

test('command uses custom transformer export path in real pipeline', function (): void {
    Storage::fake();

    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'project-a',
    ]);

    console_seed_project_settings($project, [
        ProjectSettingKey::TranslatedLanguages->value => json_encode([], JSON_THROW_ON_ERROR),
        ProjectSettingKey::CdnOutputTransformer->value => <<<'TS'
function getOutputFiles(
  translationData: Record<string, string>,
  outputLanguage: string,
): { filename: string; content: string }[] {
  return [{
    filename: `translations/${outputLanguage}.json`,
    content: JSON.stringify(translationData),
  }];
}
TS,
    ]);
    console_seed_translation($project, 'greeting.hello', language_token('en'), 'Hello');

    $this->mock(SandboxExportFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn([
            [
                'filename' => 'translations/en.json',
                'content' => '{"greeting.hello":"Hello"}',
            ],
        ]);

    $this->artisan('translations:test-export', [
        'team' => $team->slug,
        'project' => $project->slug,
    ])
        ->expectsOutputToContain('custom transformer: active (length:')
        ->expectsOutputToContain('transformer output filenames are determined by getOutputFiles(...)')
        ->expectsOutputToContain('configured languages: {"l":"en","f":null}')
        ->expectsOutputToContain(sprintf('projects/%s/translations/en.json', $project->public_id))
        ->expectsOutputToContain('Completed: 1 language(s), 1 file(s) written')
        ->assertSuccessful();

    Storage::assertExists(sprintf('projects/%s/translations/en.json', $project->public_id));
});
