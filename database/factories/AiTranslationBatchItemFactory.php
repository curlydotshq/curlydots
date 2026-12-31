<?php

namespace Database\Factories;

use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiTranslationBatchItem>
 */
class AiTranslationBatchItemFactory extends Factory
{
    /**
     * @var class-string<AiTranslationBatchItem>
     */
    protected $model = AiTranslationBatchItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_translation_batch_id' => AiTranslationBatch::factory(),
            'translation_key_id' => TranslationKey::factory(),
            'project_id' => null,
            'team_id' => null,
            'source_value_id' => null,
            'source_context_hash' => null,
            'target_version' => 0,
            'status' => AiTranslationBatchItemStatus::Pending,
        ];
    }
}
