<?php

use App\Models\Project;
use App\Models\Team;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Services\SandboxTranslationParserService;
use App\Modules\Translations\Services\TranslationSyncCliRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

test('curlydots cli api url config has no app url fallback', function (): void {
    $configContents = file_get_contents(config_path('curlydots_cli.php'));

    expect($configContents)
        ->toContain("'api_url' => env('CURLYDOTS_CLI_API_URL'),")
        ->not->toContain("env('APP_URL'")
        ->not->toContain('CURLYDOTS_CLI_COMMAND')
        ->not->toContain('checkout_base_path');
});

test('translation sync cli runner delegates the complete operation to the sandbox', function (): void {
    $team = Team::factory()->create(['slug' => 'acme']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'demo',
    ]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Rules',
        translation_context: 'Context',
        cdn_output_transformer: '',
        mode: ProjectMode::PullRequest->value,
        github_repository: 'octo/example',
        github_base_branch: 'main',
        automatic_pr_creation: AutomaticPrCreationMode::MergeMainBranch->value,
        github_access_token: 'github_pat_test_123',
        github_webhook_secret: 'webhook-secret',
        cli_translations_dir: 'resources/lang',
        cli_parser_file: 'tools/curlydots-parser.ts',
        cli_extensions: 'ts,tsx,vue',
        pr_output_transformer: 'function getPullRequestFiles() { return []; }',
    ));

    Config::set('curlydots_cli.api_url', 'https://admin.example.test');
    Config::set('curlydots_cli.api_token', 'curlydots_api_token');

    $this->mock(SandboxTranslationParserService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('sync')
            ->once()
            ->withArgs(fn (
                string $repository,
                string $baseBranch,
                string $accessToken,
                string $teamSlug,
                string $projectSlug,
                string $apiUrl,
                string $apiToken,
                string $translationsDirectory,
                string $sourceLanguage,
                string $parserFile,
                ?string $idempotencyKey,
                string $extensions,
            ): bool => $repository === 'octo/example'
                && $baseBranch === 'main'
                && $accessToken === 'github_pat_test_123'
                && $teamSlug === 'acme'
                && $projectSlug === 'demo'
                && $apiUrl === 'https://admin.example.test'
                && $apiToken === 'curlydots_api_token'
                && $translationsDirectory === 'resources/lang'
                && $sourceLanguage === 'en'
                && $parserFile === 'tools/curlydots-parser.ts'
                && $idempotencyKey === 'delivery-123'
                && $extensions === 'ts,tsx,vue');
    });

    app(TranslationSyncCliRunner::class)->run($project, 'delivery-123');
});

test('translation sync cli runner mints a project-scoped ephemeral token and revokes it after sync', function (): void {
    $team = Team::factory()->create(['slug' => 'acme']);
    $owner = \App\Models\User::factory()->create();
    $team->users()->attach($owner->id, ['role' => 'owner']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'demo',
    ]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Rules',
        translation_context: 'Context',
        cdn_output_transformer: '',
        mode: ProjectMode::PullRequest->value,
        github_repository: 'octo/example',
        github_base_branch: 'main',
        automatic_pr_creation: AutomaticPrCreationMode::MergeMainBranch->value,
        github_access_token: 'github_pat_test_123',
        github_webhook_secret: 'webhook-secret',
        cli_translations_dir: 'resources/lang',
        cli_parser_file: '',
        cli_extensions: '',
        pr_output_transformer: 'function getPullRequestFiles() { return []; }',
    ));

    Config::set('curlydots_cli.api_url', 'https://admin.example.test');
    Config::set('curlydots_cli.api_token', '');

    $this->mock(SandboxTranslationParserService::class, function (MockInterface $mock) use ($owner, $project): void {
        $mock->shouldReceive('sync')
            ->once()
            ->withArgs(function (
                string $repository,
                string $baseBranch,
                string $accessToken,
                string $teamSlug,
                string $projectSlug,
                string $apiUrl,
                string $apiToken,
            ) use ($owner, $project): bool {
                $storedToken = $owner->tokens()->sole();

                return $apiToken !== ''
                    && $storedToken->abilities === ['translation-sync:run', sprintf('translation-sync:project:%d', $project->id)];
            });
    });

    app(TranslationSyncCliRunner::class)->run($project, 'delivery-456');

    expect($owner->tokens()->count())->toBe(0);
});
