<?php

namespace Database\Factories;

use App\Models\Team;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Services\StripeCatalog;
use App\Modules\Billing\Services\TermsVersions;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A consumer's open (not yet paid) order for AI credit.
 *
 * @extends Factory<BillingContract>
 */
class BillingContractFactory extends Factory
{
    /**
     * @var class-string<BillingContract>
     */
    protected $model = BillingContract::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'buyer_email' => fake()->safeEmail(),
            'kind' => ContractKind::Credit,
            'billing_interval' => null,
            'price_cents' => 2500,
            'currency' => 'eur',
            'credit_usd_cents' => fn (array $attributes): ?int => $attributes['kind'] === ContractKind::Credit ? $attributes['price_cents'] : null,
            'is_business' => false,
            'early_start_consented_at' => now(),
            'terms_version' => fn (): string => app(TermsVersions::class)->current(),
            'terms_sha256' => fn (array $attributes): string => app(TermsVersions::class)->sha256($attributes['terms_version'], $attributes['locale'] ?? 'en'),
        ];
    }

    public function plan(BillingInterval $interval = BillingInterval::Monthly): static
    {
        return $this->state(fn (): array => [
            'kind' => ContractKind::Plan,
            'billing_interval' => $interval,
            'price_cents' => StripeCatalog::mock()->net[$interval->value],
        ]);
    }

    public function business(): static
    {
        return $this->state(fn (): array => [
            'is_business' => true,
            'company_name' => 'Acme GmbH',
            'vat_id' => 'DE123456789',
            'early_start_consented_at' => null,
        ]);
    }
}
