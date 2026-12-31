<?php

namespace Database\Factories;

use App\Models\Team;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiUsageRecord>
 */
class AiUsageRecordFactory extends Factory
{
    /**
     * @var class-string<AiUsageRecord>
     */
    protected $model = AiUsageRecord::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'project_id' => null,
            'translation_key_id' => null,
            'language_code' => 'de',
            'feature' => AiUsageFeature::Translation,
            'provider' => 'openai',
            'model' => 'gpt-6.1-terra',
            'processing_mode' => AiProcessingMode::Standard,
            'credential_source' => AiCredentialSource::Platform,
            'status' => AiUsageStatus::Succeeded,
            'input_tokens' => 1200,
            'cached_input_tokens' => 0,
            'output_tokens' => 400,
            'reasoning_tokens' => 350,
            'list_price_usd_micros' => 3200,
            'provider_cost_usd_micros' => 3200,
            'billed_usd_micros' => 3520,
            'provider_request_id' => null,
            'error_code' => null,
            'duration_ms' => 2500,
        ];
    }

    public function batch(): static
    {
        return $this->state(fn (array $attributes): array => [
            'processing_mode' => AiProcessingMode::Batch,
            'provider_cost_usd_micros' => intdiv((int) $attributes['list_price_usd_micros'], 2),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => AiUsageStatus::Failed,
            'output_tokens' => 0,
            'reasoning_tokens' => 0,
            'list_price_usd_micros' => 0,
            'provider_cost_usd_micros' => 0,
            'billed_usd_micros' => 0,
            'error_code' => 'provider_error',
        ]);
    }

    public function withTeamKey(): static
    {
        return $this->state(fn (): array => [
            'credential_source' => AiCredentialSource::Team,
            'provider_cost_usd_micros' => 0,
            'billed_usd_micros' => 0,
        ]);
    }
}
