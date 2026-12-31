<?php

namespace App\Modules\Translations\Models;

use App\Models\Team;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use Database\Factories\AiTranslationBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One request to a provider's batch API, holding translations into one language.
 *
 * team_id is set when the batch is sent with that team's own key; platform-key
 * batches can hold keys of several teams. credential_version names the stored key
 * a team batch was submitted with (never the key itself); the batch is only ever
 * polled with that key.
 *
 * submission_token is a random value set when the row is created; the provider
 * batch is tagged with it and the items' custom IDs are derived from it.
 * submission_started_at is written before the create request goes out. A batch that has it
 * but no provider_batch_id may exist at the provider (status unconfirmed) and is
 * looked up before its keys are sent again or its holds released.
 *
 * @property int $id
 * @property int|null $team_id
 * @property string $provider
 * @property string $model
 * @property AiCredentialSource $credential_source
 * @property string|null $credential_version
 * @property string $source_language
 * @property string $target_language
 * @property string|null $provider_batch_id
 * @property string|null $submission_token
 * @property string|null $logical_job_id
 * @property Carbon|null $submission_started_at
 * @property AiTranslationBatchStatus $status
 * @property bool $fallback_pending
 * @property Carbon|null $submitted_at
 * @property Carbon|null $cancel_requested_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AiTranslationBatch extends Model
{
    /**
     * @use HasFactory<AiTranslationBatchFactory>
     */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'provider',
        'model',
        'credential_source',
        'credential_version',
        'source_language',
        'target_language',
        'provider_batch_id',
        'submission_token',
        'logical_job_id',
        'submission_started_at',
        'status',
        'fallback_pending',
        'submitted_at',
        'cancel_requested_at',
        'finished_at',
    ];

    protected static function newFactory(): AiTranslationBatchFactory
    {
        return AiTranslationBatchFactory::new();
    }

    /**
     * The token exists from the start, because the items' custom IDs are derived
     * from it before the create request is built.
     */
    protected static function booted(): void
    {
        static::creating(static function (self $batch): void {
            $batch->submission_token ??= (string) Str::uuid();
        });
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return HasMany<AiTranslationBatchItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(AiTranslationBatchItem::class)->chaperone('batch');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credential_source' => AiCredentialSource::class,
            'status' => AiTranslationBatchStatus::class,
            'fallback_pending' => 'boolean',
            'submitted_at' => 'datetime',
            'submission_started_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
