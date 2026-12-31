<?php

namespace App\Modules\AiUsage\Models;

use App\Models\Project;
use App\Models\Team;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\Translations\Models\TranslationKey;
use Database\Factories\AiUsageRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One row per request sent to an AI provider. This ledger is the single source of
 * truth for AI usage: admin reporting reads it, and a team's AI credit balance is
 * its credit purchases minus the sum of billed_usd_micros.
 *
 * All money columns are USD micros (1 USD = 1,000,000) and are frozen when the row
 * is written, so later price or markup changes never rewrite history:
 * - list_price_usd_micros: the provider's standard list price for the tokens used.
 * - provider_cost_usd_micros: what the provider charges us (lower for batch).
 * - billed_usd_micros: what the team is charged (0 for failed requests and team keys).
 *
 * output_tokens includes reasoning_tokens; input_tokens includes cached_input_tokens.
 *
 * @property int $id
 * @property int|null $team_id
 * @property int|null $project_id
 * @property int|null $translation_key_id
 * @property string|null $language_code
 * @property AiUsageFeature $feature
 * @property string $provider
 * @property string $model
 * @property AiProcessingMode $processing_mode
 * @property AiCredentialSource $credential_source
 * @property AiUsageStatus $status
 * @property int $input_tokens
 * @property int $cached_input_tokens
 * @property int $output_tokens
 * @property int $reasoning_tokens
 * @property int $list_price_usd_micros
 * @property int $provider_cost_usd_micros
 * @property int $billed_usd_micros
 * @property string|null $provider_request_id
 * @property string|null $error_code
 * @property int|null $duration_ms
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AiUsageRecord extends Model
{
    /**
     * @use HasFactory<AiUsageRecordFactory>
     */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'project_id',
        'translation_key_id',
        'language_code',
        'feature',
        'provider',
        'model',
        'processing_mode',
        'credential_source',
        'status',
        'input_tokens',
        'cached_input_tokens',
        'output_tokens',
        'reasoning_tokens',
        'list_price_usd_micros',
        'provider_cost_usd_micros',
        'billed_usd_micros',
        'provider_request_id',
        'error_code',
        'duration_ms',
    ];

    protected static function newFactory(): AiUsageRecordFactory
    {
        return AiUsageRecordFactory::new();
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<TranslationKey, $this>
     */
    public function translationKey(): BelongsTo
    {
        return $this->belongsTo(TranslationKey::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'feature' => AiUsageFeature::class,
            'processing_mode' => AiProcessingMode::class,
            'credential_source' => AiCredentialSource::class,
            'status' => AiUsageStatus::class,
            'input_tokens' => 'integer',
            'cached_input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'list_price_usd_micros' => 'integer',
            'provider_cost_usd_micros' => 'integer',
            'billed_usd_micros' => 'integer',
            'duration_ms' => 'integer',
        ];
    }
}
