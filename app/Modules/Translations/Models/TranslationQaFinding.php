<?php

namespace App\Modules\Translations\Models;

use App\Models\Project;
use App\Models\User;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Traits\HasPublicId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A discrepancy between the current versions of a source text and its translation. The row
 * stays the same while the discrepancy does, across new versions of either text, so nobody
 * is told about it twice and it is corrected for money at most once. It is deleted when
 * the discrepancy is gone.
 *
 * @property int $id
 * @property string $public_id
 * @property int $project_id
 * @property int $translation_key_id
 * @property string $language_code
 * @property int $source_value_id
 * @property int $target_value_id
 * @property string $fingerprint
 * @property TranslationQaCheck $check_type
 * @property TranslationQaSeverity $severity
 * @property TranslationQaConfidence $confidence
 * @property bool $repairable
 * @property string|null $expected
 * @property string|null $actual
 * @property bool $is_notifiable False for what the first check of an existing translation found.
 * @property Carbon|null $repair_attempted_at When a paid correction did not resolve it.
 * @property Carbon|null $dismissed_at
 * @property int|null $dismissed_by_user_id
 * @property int|null $dismissed_source_value_id The dismissal only counts for these two versions.
 * @property int|null $dismissed_target_value_id
 * @property Carbon $created_at
 * @property-read Project $project
 * @property-read TranslationKey $translationKey
 * @property-read TranslationValue $sourceValue
 * @property-read TranslationValue $targetValue
 */
class TranslationQaFinding extends Model
{
    /** @use HasPublicId<TranslationQaFinding> */
    use HasPublicId;

    /** @var list<string> */
    protected $fillable = [
        'project_id', 'translation_key_id', 'language_code', 'source_value_id', 'target_value_id', 'fingerprint', 'check_type', 'severity',
        'confidence', 'repairable', 'expected', 'actual', 'is_notifiable', 'repair_attempted_at', 'dismissed_at', 'dismissed_by_user_id',
        'dismissed_source_value_id', 'dismissed_target_value_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'check_type' => TranslationQaCheck::class,
            'severity' => TranslationQaSeverity::class,
            'confidence' => TranslationQaConfidence::class,
            'repairable' => 'boolean',
            'is_notifiable' => 'boolean',
            'repair_attempted_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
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
     * @return BelongsTo<TranslationValue, $this>
     */
    public function sourceValue(): BelongsTo
    {
        return $this->belongsTo(TranslationValue::class, 'source_value_id');
    }

    /**
     * @return BelongsTo<TranslationValue, $this>
     */
    public function targetValue(): BelongsTo
    {
        return $this->belongsTo(TranslationValue::class, 'target_value_id');
    }

    /**
     * People a digest already told about it.
     *
     * @return BelongsToMany<User, $this>
     */
    public function notifiedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'translation_qa_notices');
    }

    /**
     * @param  Builder<TranslationQaFinding>  $query
     * @return Builder<TranslationQaFinding>
     */
    public function scopeUnresolved(Builder $query): Builder
    {
        return $query->where(static fn (Builder $finding) => $finding
            ->whereNull('dismissed_at')
            ->orWhereColumn('dismissed_source_value_id', '!=', 'source_value_id')
            ->orWhereColumn('dismissed_target_value_id', '!=', 'target_value_id'));
    }

    public function isDismissed(): bool
    {
        return $this->dismissed_at !== null
            && $this->dismissed_source_value_id === $this->source_value_id
            && $this->dismissed_target_value_id === $this->target_value_id;
    }
}
