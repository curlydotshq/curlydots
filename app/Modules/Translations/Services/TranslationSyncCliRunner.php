<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use RuntimeException;

class TranslationSyncCliRunner
{
    public function __construct(
        private ProjectSettingsService $projectSettingsService,
        private LanguageTokenService $languageTokenService,
        private SandboxTranslationParserService $sandboxTranslationParserService,
    ) {}

    public function run(Project $project, ?string $githubDeliveryId = null): void
    {
        $project->loadMissing('team');

        $settings = $this->projectSettingsService->getForProject($project);
        if (
            $settings->mode !== ProjectMode::PullRequest->value
            || $settings->automatic_pr_creation !== AutomaticPrCreationMode::MergeMainBranch->value
        ) {
            return;
        }

        $githubAccessToken = $this->projectSettingsService->getGithubAccessTokenForProject($project);
        if ($githubAccessToken === null) {
            throw new RuntimeException('Project settings are missing github_access_token.');
        }

        $configuredApiToken = trim((string) config('curlydots_cli.api_token', ''));
        $ephemeralToken = null;
        $actor = $project->team->users()->orderByRaw("CASE WHEN team_user.role = 'owner' THEN 0 ELSE 1 END")->first();
        if ($actor !== null) {
            $ephemeralToken = $actor->createToken(
                sprintf('translation-sync:%s', $project->slug),
                ['translation-sync:run', sprintf('translation-sync:project:%d', $project->id)],
                now()->addMinutes(15),
            );
            $apiToken = $ephemeralToken->plainTextToken;
        } elseif ($configuredApiToken !== '') {
            $apiToken = $configuredApiToken;
        } else {
            throw new RuntimeException('Cannot mint a translation sync token: project team has no members.');
        }

        $repository = trim($settings->github_repository);
        $baseBranch = trim($settings->github_base_branch);
        if ($repository === '' || $baseBranch === '') {
            $ephemeralToken?->accessToken->delete();
            throw new RuntimeException('Project settings are missing GitHub repository or base branch.');
        }

        $sourceLanguage = $this->languageTokenService->bcp47Tag($settings->default_language);
        $translationsDirectory = str_replace('\\', '/', trim($settings->cli_translations_dir));
        $parserFile = str_replace('\\', '/', trim($settings->cli_parser_file));

        try {
            if (! Project::query()->whereKey($project->id)->exists()) {
                return;
            }

            $this->sandboxTranslationParserService->sync(
                repository: $repository,
                baseBranch: $baseBranch,
                accessToken: $githubAccessToken,
                teamSlug: $project->team->slug,
                projectSlug: $project->slug,
                apiUrl: $this->apiUrl(),
                apiToken: $apiToken,
                translationsDirectory: $translationsDirectory,
                sourceLanguage: $sourceLanguage,
                parserFile: $parserFile,
                idempotencyKey: $githubDeliveryId,
                extensions: $settings->cli_extensions,
            );
        } finally {
            $ephemeralToken?->accessToken->delete();
        }
    }

    private function apiUrl(): string
    {
        $apiUrl = trim((string) config('curlydots_cli.api_url', ''));
        if ($apiUrl === '') {
            throw new RuntimeException('CURLYDOTS_CLI_API_URL is not configured.');
        }

        return $apiUrl;
    }
}
