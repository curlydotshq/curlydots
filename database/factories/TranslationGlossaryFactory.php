<?php

namespace Database\Factories;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Models\TranslationGlossary;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TranslationGlossary>
 */
class TranslationGlossaryFactory extends Factory
{
    /**
     * @var class-string<TranslationGlossary>
     */
    protected $model = TranslationGlossary::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $languages = app(LanguageTokenService::class);

        return [
            'project_id' => Project::factory(),
            'source_language' => $languages->normalizeTokenOrLanguage('en'),
            'target_language' => $languages->normalizeTokenOrLanguage('de'),
            'terms' => ['workspace' => ['translation' => 'Arbeitsbereich', 'meaning' => 'shared area of a team']],
            'requests' => 1,
        ];
    }
}
