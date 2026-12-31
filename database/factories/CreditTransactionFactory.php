<?php

namespace Database\Factories;

use App\Models\Team;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Models\CreditTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CreditTransaction>
 */
class CreditTransactionFactory extends Factory
{
    /**
     * @var class-string<CreditTransaction>
     */
    protected $model = CreditTransaction::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'type' => CreditTransactionType::StarterGrant,
            'amount_usd_micros' => 5_000_000,
        ];
    }

    /**
     * $10 of credit, bought for €10 without VAT (reverse charge).
     */
    public function purchase(): static
    {
        return $this->state(fn (): array => [
            'type' => CreditTransactionType::Purchase,
            'amount_usd_micros' => 10_000_000,
            'paid_cents' => 1000,
            'paid_currency' => 'eur',
            'stripe_checkout_session_id' => 'cs_test_'.Str::random(24),
            'stripe_payment_intent_id' => 'pi_test_'.Str::random(24),
        ]);
    }
}
