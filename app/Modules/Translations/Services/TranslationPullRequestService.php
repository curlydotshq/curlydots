<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Models\Team;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\Exports\PullRequestTransformerContextService;
use App\Modules\Translations\Services\Exports\GithubPullRequestService;
use App\Modules\Translations\Services\Exports\SandboxPullRequestFunctionService;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class TranslationPullRequestService
{
    public function __construct(
        private ProjectSettingsService $projectSettingsService,
        private TranslationValueRepository $translationValueRepository,
        private PullRequestTransformerContextService $pullRequestTransformerContextService,
        private SandboxPullRequestFunctionService $sandboxPullRequestFunctionService,
        private GithubPullRequestService $githubPullRequestService,
    ) {}

    /**
     * @param  list<string>|null  $selectedLanguages
     * @return array{status: 'created'|'noop', branch: string, changed_files_count: int, pr_url: ?string}
     */
    public function createForProject(
        Project $project,
        Team $team,
        string $repository,
        string $baseBranch,
        string $accessToken,
        string $transformerCode,
        ?array $selectedLanguages = null,
        ?string $branchName = null,
        ?string $title = null,
        ?string $body = null,
    ): array {
        $languages = $selectedLanguages ?? $this->projectSettingsService->getOrderedLanguages($project);
        if ($languages === []) {
            throw new RuntimeException('No project languages are configured for pull request export.');
        }

        $translationsByLanguage = [];
        foreach ($languages as $language) {
            $translationsByLanguage[$this->pullRequestTransformerContextService->outputLanguage($language)] =
                $this->translationValueRepository->getLatestValuesForProjectLanguage($project, $language);
        }

        $metadata = $this->pullRequestTransformerContextService->metadata(
            project: $project,
            team: $team,
            translationsByLanguage: $translationsByLanguage,
        );

        $files = $this->sandboxPullRequestFunctionService->execute(
            transformerCode: $transformerCode,
            translationsByLanguage: $translationsByLanguage,
            metadata: $metadata,
        );

        if ($files === []) {
            throw new RuntimeException('Pull request transformer returned no files.');
        }

        $duplicateCacheKey = $this->buildDuplicatePullRequestCacheKey(
            project: $project,
            repository: $repository,
            baseBranch: $baseBranch,
            files: $files,
        );

        if (! Cache::add($duplicateCacheKey, true, now()->addMinutes(10))) {
            throw new RuntimeException('A matching translation pull request export was already started recently.');
        }

        $resolvedBranchName = trim((string) $branchName) !== ''
            ? trim((string) $branchName)
            : sprintf('curlydots/%s/%s', $project->slug, now()->utc()->format('YmdHis'));
        $resolvedTitle = trim((string) $title) !== ''
            ? trim((string) $title)
            : sprintf('Update translation exports for %s', $project->name);
        $resolvedBody = trim((string) $body) !== ''
            ? trim((string) $body)
            : $this->buildDefaultBody($project, $languages);

        try {
            return $this->githubPullRequestService->createPullRequest(
                repository: $repository,
                baseBranch: $baseBranch,
                accessToken: $accessToken,
                files: $files,
                branchName: $resolvedBranchName,
                title: $resolvedTitle,
                body: $resolvedBody,
            );
        } catch (Throwable $exception) {
            Cache::forget($duplicateCacheKey);

            throw $exception;
        }
    }

    /** @param  list<array{filename: string, content: string}>  $files */
    private function buildDuplicatePullRequestCacheKey(
        Project $project,
        string $repository,
        string $baseBranch,
        array $files,
    ): string {
        $payload = [
            'project_id' => $project->public_id,
            'repository' => $repository,
            'base_branch' => $baseBranch,
            'files' => $files,
        ];

        return 'translations:create-pr:'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<string>  $selectedLanguages
     */
    private function buildDefaultBody(Project $project, array $selectedLanguages): string
    {
        return sprintf(
            "Automated translation export update.\n\nProject: %s (%s)\nLanguages: %s\nGenerated at: %s",
            $project->name,
            $project->slug,
            implode(', ', $selectedLanguages),
            now()->toIso8601String(),
        );
    }
}
