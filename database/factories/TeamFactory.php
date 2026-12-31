<?php

namespace Database\Factories;

use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Services\CreditLedger;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Team>
 */
class TeamFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name),
        ];
    }

    public function withVerifiedOwner(): static
    {
        return $this->afterCreating(function (Team $team): void {
            User::factory()->asTeamOwner($team)->create();
            app(CreditLedger::class)->grantStarterCredit($team);
        });
    }
}
