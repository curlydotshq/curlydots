<?php

namespace Database\Factories;

use App\Enums\CliTokenScope;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Models\CliPairingSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Modules\CliAuth\Models\CliPairingSession>
 */
class CliPairingSessionFactory extends Factory
{
    /**
     * @var class-string<CliPairingSession>
     */
    protected $model = CliPairingSession::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $pairingCode = (string) Str::upper(Str::random(8));
        $pollToken = Str::random(64);

        return [
            'pairing_code_hash' => CliPairingSession::pairingCodeHash($pairingCode),
            'poll_token_hash' => CliPairingSession::pollTokenHash($pollToken),
            'device_label' => fake()->words(2, true) . ' Device',
            'fingerprint_hash' => hash('sha256', Str::random(32)),
            'cli_version' => fake()->numerify('#.#.#'),
            'status' => CliPairingSession::STATUS_PENDING,
            'scopes' => [CliTokenScope::TranslationsWrite->value],
            'user_id' => null,
            'team_id' => null,
            'project_id' => null,
            'expires_at' => now()->addMinutes(5),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CliPairingSession::STATUS_APPROVED,
            'approved_at' => now(),
            'user_id' => User::factory(),
        ]);
    }

    public function denied(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CliPairingSession::STATUS_DENIED,
            'denied_at' => now(),
            'denied_reason' => fake()->sentence(),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CliPairingSession::STATUS_EXPIRED,
            'expires_at' => now()->subMinutes(10),
        ]);
    }

    public function withProject(): static
    {
        return $this->state(fn (array $attributes) => [
            'project_id' => Project::factory(),
        ]);
    }

    public function withTeam(): static
    {
        return $this->state(fn (array $attributes) => [
            'team_id' => Team::factory(),
            'project_id' => null,
        ]);
    }
}
