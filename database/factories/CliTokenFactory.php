<?php

namespace Database\Factories;

use App\Enums\CliTokenScope;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Modules\CliAuth\Models\CliToken>
 */
class CliTokenFactory extends Factory
{
    /**
     * @var class-string<CliToken>
     */
    protected $model = CliToken::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $plainToken = Str::random(40);

        return [
            'type' => CliToken::TYPE_CLI_SESSION,
            'name' => fake()->words(2, true) . ' Token',
            'scopes' => [CliTokenScope::TranslationsWrite->value],
            'token_hash' => hash('sha256', $plainToken),
            'secret_suffix' => Str::upper(Str::substr($plainToken, -6)),
            'user_id' => User::factory(),
            'team_id' => null,
            'project_id' => null,
            'expires_at' => now()->addDays(30),
        ];
    }

    public function apiToken(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => CliToken::TYPE_API_TOKEN,
        ]);
    }

    public function projectScoped(): static
    {
        return $this->state(fn (array $attributes) => [
            'project_id' => Project::factory(),
        ]);
    }

    public function teamScoped(): static
    {
        return $this->state(fn (array $attributes) => [
            'team_id' => Team::factory(),
            'project_id' => null,
        ]);
    }

    public function withWildcardScope(): static
    {
        return $this->state(fn (array $attributes) => [
            'scopes' => [CliTokenScope::Wildcard->value],
        ]);
    }

    public function deactivated(): static
    {
        return $this->state(fn (array $attributes) => [
            'deactivated_at' => now(),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->subDays(1),
        ]);
    }
}
