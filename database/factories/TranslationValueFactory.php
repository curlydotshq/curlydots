<?php

namespace Database\Factories;

use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TranslationValue>
 */
class TranslationValueFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<TranslationValue>
     */
    protected $model = TranslationValue::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'translation_key_id' => TranslationKey::factory(),
            'language_code' => fake()->randomElement(['en', 'es', 'fr', 'de', 'it', 'pt', 'nl', 'ja', 'zh', 'ko']),
            'translation_value' => fake()->sentence(),
            'is_ai_translation' => false,
            'version' => 0,
            'reasoning' => null,
        ];
    }

    /**
     * Indicate that this is an AI-generated translation.
     */
    public function aiGenerated(?string $reasoning = null): static
    {
        return $this->state(fn (array $attributes) => [
            'is_ai_translation' => true,
            'reasoning' => $reasoning ?? fake()->paragraph(),
        ]);
    }

    /**
     * Set a specific version number.
     */
    public function version(int $version): static
    {
        return $this->state(fn (array $attributes) => [
            'version' => $version,
        ]);
    }

    /**
     * Set a specific language code.
     */
    public function forLanguage(string $languageCode): static
    {
        return $this->state(fn (array $attributes) => [
            'language_code' => $languageCode,
        ]);
    }
}
