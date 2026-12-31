<?php

namespace App\Modules\Translations\Services\Exports;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectLifecycleLock;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Storage;

abstract class TranslationExportBase
{
    public function __construct(
        protected TranslationValueRepository $translationValueRepository,
        protected LanguageTokenService $languageTokenService,
    )
    {
    }

    public function export(Project $project, string $languageCode): void
    {
        $translations = $this->translationValueRepository->getLatestValuesForProjectLanguage($project, $languageCode);
        $payload = $this->serialize($translations);
        $path = $this->buildPath($project, $languageCode);

        app(ProjectLifecycleLock::class)->withLock($project->public_id, static function () use ($project, $path, $payload): void {
            if (! Project::query()->whereKey($project->id)->exists()) {
                return;
            }

            Storage::put($path, $payload);
        });
    }

    /**
     * @param array<string, string> $translations
     */
    abstract protected function serialize(array $translations): string;

    abstract protected function formatExtension(): string;

    protected function buildPath(Project $project, string $languageCode): string
    {
        $parsedLanguage = $this->languageTokenService->parseTokenOrLanguage($languageCode);
        $fileLanguage = $parsedLanguage['l'];

        if ($parsedLanguage['f'] !== null) {
            $fileLanguage .= '_'.$parsedLanguage['f'];
        }

        return sprintf('projects/%s/%s.%s', $project->public_id, $fileLanguage, $this->formatExtension());
    }
}
