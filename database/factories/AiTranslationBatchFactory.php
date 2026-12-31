<?php

namespace Database\Factories;

use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Models\AiTranslationBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiTranslationBatch>
 */
class AiTranslationBatchFactory extends Factory
{
    /**
     * @var class-string<AiTranslationBatch>
     */
    protected $model = AiTranslationBatch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => null,
            'provider' => 'openai',
            'model' => 'gpt-6.1-terra',
            'credential_source' => AiCredentialSource::Platform,
            'source_language' => 'en',
            'target_language' => 'de',
            'provider_batch_id' => 'batch_'.fake()->unique()->bothify('????????'),
            'status' => AiTranslationBatchStatus::Submitted,
            'submitted_at' => now(),
            'cancel_requested_at' => null,
            'finished_at' => null,
        ];
    }
}
