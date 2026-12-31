<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectSetting>
 */
class ProjectSettingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'setting_key' => fake()->unique()->slug(2, '_'),
            'setting_value' => fake()->word(),
        ];
    }

    /**
     * Set a specific setting key and value.
     */
    public function setting(string $key, string $value): static
    {
        return $this->state(fn (array $attributes) => [
            'setting_key' => $key,
            'setting_value' => $value,
        ]);
    }
}
