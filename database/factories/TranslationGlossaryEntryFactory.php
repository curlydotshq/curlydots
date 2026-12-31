<?php

namespace Database\Factories;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Models\TranslationGlossaryEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TranslationGlossaryEntry>
 */
class TranslationGlossaryEntryFactory extends Factory
{
    /**
     * @var class-string<TranslationGlossaryEntry>
     */
    protected $model = TranslationGlossaryEntry::class;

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
            'term' => 'Workspace',
            'senses' => [['translation' => 'Teambereich', 'meaning' => null]],
        ];
    }

    public function removed(): static
    {
        return $this->state(['senses' => null]);
    }
}
