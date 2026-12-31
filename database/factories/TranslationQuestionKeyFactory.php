<?php

namespace Database\Factories;

use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQuestion;
use App\Modules\Translations\Models\TranslationQuestionKey;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TranslationQuestionKey>
 */
class TranslationQuestionKeyFactory extends Factory
{
    /**
     * @var class-string<TranslationQuestionKey>
     */
    protected $model = TranslationQuestionKey::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'translation_question_id' => TranslationQuestion::factory(),
            'translation_key_id' => TranslationKey::factory(),
            'source_value_id' => TranslationValue::factory()->forLanguage('en'),
            'language_codes' => ['de'],
            'top_likelihood' => 50,
            'is_excluded' => false,
        ];
    }
}
