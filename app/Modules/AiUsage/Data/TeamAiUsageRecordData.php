<?php

namespace App\Modules\AiUsage\Data;

use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Services\UsageCharges;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One request as the customer sees it: never what the provider charged us. With
 * billing, also what it was charged in AI credit; null without billing. Which provider
 * and model ran is only told for requests on the team's own key.
 */
#[TypeScript]
class TeamAiUsageRecordData extends Data
{
    public function __construct(
        public int $id,
        public string $created_at,
        public ?string $project_name,
        public ?string $translation_key,
        public ?string $language_code,
        public string $feature,
        public ?string $provider,
        public ?string $model,
        public string $processing_mode,
        public string $credential_source,
        public string $status,
        public int $input_tokens,
        public int $cached_input_tokens,
        public int $output_tokens,
        public int $list_price_usd_micros,
        public int $billed_usd_micros,
        public ?int $charged_usd_micros = null,
    ) {}

    public static function fromModel(AiUsageRecord $record, ?UsageCharges $charges = null): self
    {
        $usedTeamKey = $record->credential_source === AiCredentialSource::Team;

        return new self(
            id: $record->id,
            created_at: $record->created_at->toIso8601String(),
            project_name: $record->project?->name,
            translation_key: $record->translationKey?->key,
            language_code: $record->language_code,
            feature: $record->feature->value,
            provider: $usedTeamKey ? $record->provider : null,
            model: $usedTeamKey ? $record->model : null,
            processing_mode: $record->processing_mode->value,
            credential_source: $record->credential_source->value,
            status: $record->status->value,
            input_tokens: $record->input_tokens,
            cached_input_tokens: $record->cached_input_tokens,
            output_tokens: $record->output_tokens,
            list_price_usd_micros: $record->list_price_usd_micros,
            billed_usd_micros: $record->billed_usd_micros,
            charged_usd_micros: $charges?->chargeOf($record),
        );
    }
}
