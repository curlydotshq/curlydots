<?php

namespace App\Modules\Translations\Services\Exports;

use App\Models\Project;
use App\Models\Team;
use App\Modules\Projects\Services\LanguageTokenService;

class PullRequestTransformerContextService
{
    public function __construct(
        private LanguageTokenService $languageTokenService,
    ) {}

    /**
     * @param  list<string>  $languages
     * @return array<string, array<string, string>>
     */
    public function sampleTranslations(array $languages): array
    {
        $translationsByLanguage = [];

        foreach ($languages as $language) {
            $translationsByLanguage[$this->outputLanguage($language)] = [
                'sample.key' => 'Sample value',
            ];
        }

        return $translationsByLanguage;
    }

    /**
     * @param  array<string, array<string, string>>  $translationsByLanguage
     * @return array{project: array{id: string, name: string, slug: string}, team: array{slug: string}, languages: list<string>, generated_at: string}
     */
    public function metadata(Project $project, Team $team, array $translationsByLanguage): array
    {
        return [
            'project' => [
                'id' => (string) $project->public_id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'team' => [
                'slug' => $team->slug,
            ],
            'languages' => array_keys($translationsByLanguage),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function outputLanguage(string $languageCode): string
    {
        $parsedLanguage = $this->languageTokenService->parseTokenOrLanguage($languageCode);
        $outputLanguage = $parsedLanguage['l'];

        if ($parsedLanguage['f'] !== null) {
            $outputLanguage .= '_'.$parsedLanguage['f'];
        }

        return $outputLanguage;
    }
}
