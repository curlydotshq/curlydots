<?php

namespace App\Modules\Projects\Services;

use App\Models\Project;
use App\Models\Team;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Translations\Services\Exports\PullRequestTransformerContextService;
use App\Modules\Translations\Services\Exports\SandboxExportFunctionService;
use App\Modules\Translations\Services\Exports\SandboxPullRequestFunctionService;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProjectSettingsTransformerValidationService
{
    public function __construct(
        private SandboxExportFunctionService $sandboxExportFunctionService,
        private SandboxPullRequestFunctionService $sandboxPullRequestFunctionService,
        private PullRequestTransformerContextService $pullRequestTransformerContextService,
    ) {}

    /**
     * @param  array{mode?: int, default_language: string, translated_languages: list<string>, cdn_output_transformer?: string, pr_output_transformer?: string}  $settings
     *
     * @throws ValidationException
     */
    public function validateForUpdate(Project $project, Team $team, array $settings): void
    {
        $mode = $settings['mode'] ?? ProjectMode::Cdn->value;

        if ($mode === ProjectMode::PullRequest->value) {
            $configuredLanguages = array_values(array_unique(array_merge(
                [$settings['default_language']],
                $settings['translated_languages'],
            )));

            $this->validatePullRequestTransformer(
                transformerCode: $settings['pr_output_transformer'] ?? '',
                errorKey: 'pr_output_transformer',
                project: $project,
                team: $team,
                configuredLanguages: $configuredLanguages,
            );

            return;
        }

        if ($mode === ProjectMode::Cdn->value) {
            $this->validateCdnTransformer($settings['cdn_output_transformer'] ?? '', 'cdn_output_transformer');
        }
    }

    /**
     * @throws ValidationException
     */
    private function validateCdnTransformer(string $transformerCode, string $errorKey): void
    {
        if (trim($transformerCode) === '') {
            return;
        }

        try {
            $this->sandboxExportFunctionService->execute(
                transformerCode: $transformerCode,
                translationData: ['sample.key' => 'Sample value'],
                outputLanguage: 'en',
            );
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                $errorKey => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  list<string>  $configuredLanguages
     *
     * @throws ValidationException
     */
    private function validatePullRequestTransformer(
        string $transformerCode,
        string $errorKey,
        Project $project,
        Team $team,
        array $configuredLanguages,
    ): void {
        if (trim($transformerCode) === '') {
            return;
        }

        $translationsByLanguage = $this->pullRequestTransformerContextService
            ->sampleTranslations($configuredLanguages);

        try {
            $this->sandboxPullRequestFunctionService->execute(
                transformerCode: $transformerCode,
                translationsByLanguage: $translationsByLanguage,
                metadata: $this->pullRequestTransformerContextService->metadata(
                    project: $project,
                    team: $team,
                    translationsByLanguage: $translationsByLanguage,
                ),
            );
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                $errorKey => $exception->getMessage(),
            ]);
        }
    }
}
