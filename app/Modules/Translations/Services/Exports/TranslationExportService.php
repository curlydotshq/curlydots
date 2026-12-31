<?php

namespace App\Modules\Translations\Services\Exports;

use App\Models\Project;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectLifecycleLock;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class TranslationExportService
{
    public function __construct(
        private ProjectSettingsService $projectSettingsService,
        private LanguageTokenService $languageTokenService,
        private TranslationValueRepository $translationValueRepository,
        private SandboxExportFunctionService $sandboxExportFunctionService,
    ) {
    }

    public function export(Project $project, string $languageCode): void
    {
        $normalizedLanguageCode = $this->languageTokenService->normalizeTokenOrLanguage($languageCode);
        $languages = $this->projectSettingsService->getOrderedLanguages($project);

        if (! in_array($normalizedLanguageCode, $languages, true)) {
            throw new UnprocessableEntityHttpException('Language is not configured for export.');
        }

        $settings = $this->projectSettingsService->getForProject($project);
        if ($settings->mode !== ProjectMode::Cdn->value) {
            return;
        }

        $customTransformer = trim($settings->cdn_output_transformer);

        if ($customTransformer !== '') {
            $this->exportWithCustomTransformer(
                project: $project,
                normalizedLanguageCode: $normalizedLanguageCode,
                transformerCode: $customTransformer,
            );

            return;
        }

        $exporter = match ($settings->cdn_output_format) {
            'json' => resolve(JsonOutput::class),
            'yaml' => resolve(YamlOutput::class),
            default => throw new UnprocessableEntityHttpException('Unsupported export format.'),
        };

        $exporter->export($project, $normalizedLanguageCode);
    }

    private function exportWithCustomTransformer(Project $project, string $normalizedLanguageCode, string $transformerCode): void
    {
        $translations = $this->translationValueRepository->getLatestValuesForProjectLanguage($project, $normalizedLanguageCode);
        $outputLanguage = $this->buildOutputLanguage($normalizedLanguageCode);
        $outputFiles = $this->sandboxExportFunctionService->execute(
            transformerCode: $transformerCode,
            translationData: $translations,
            outputLanguage: $outputLanguage,
        );

        app(ProjectLifecycleLock::class)->withLock($project->public_id, static function () use ($project, $outputFiles): void {
            if (! Project::query()->whereKey($project->id)->exists()) {
                return;
            }

            foreach ($outputFiles as $outputFile) {
                $path = sprintf('projects/%s/%s', $project->public_id, $outputFile['filename']);

                try {
                    Storage::put($path, $outputFile['content']);
                } catch (\Throwable $exception) {
                    throw new RuntimeException(sprintf('Failed to store transformed export file "%s".', $outputFile['filename']), 0, $exception);
                }
            }
        });
    }

    private function buildOutputLanguage(string $normalizedLanguageCode): string
    {
        $parsedLanguage = $this->languageTokenService->parseTokenOrLanguage($normalizedLanguageCode);
        $outputLanguage = $parsedLanguage['l'];

        if ($parsedLanguage['f'] !== null) {
            $outputLanguage .= '_'.$parsedLanguage['f'];
        }

        return $outputLanguage;
    }
}
