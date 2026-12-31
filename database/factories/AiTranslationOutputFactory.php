<?php

namespace Database\Factories;

use App\Modules\Translations\Models\AiTranslationOutput;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiTranslationOutput>
 */
class AiTranslationOutputFactory extends Factory
{
    /**
     * @var class-string<AiTranslationOutput>
     */
    protected $model = AiTranslationOutput::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'spend_key' => 'standard:'.fake()->uuid().':'.fake()->numberBetween(1, 1000),
            'response' => (string) json_encode(['translated_value' => fake()->sentence()]),
        ];
    }
}
