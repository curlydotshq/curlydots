<?php

namespace Database\Factories\Modules\Translations\Models;

use App\Models\Project;
use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TranslationKey>
 */
class TranslationKeyFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<TranslationKey>
     */
    protected $model = TranslationKey::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'key' => fake()->unique()->slug(3, '.'),
            'context' => fake()->optional(0.7)->sentence(),
        ];
    }

    /**
     * Indicate that the key has detailed context.
     */
    public function withContext(string $context): static
    {
        return $this->state(fn (array $attributes) => [
            'context' => $context,
        ]);
    }
}
