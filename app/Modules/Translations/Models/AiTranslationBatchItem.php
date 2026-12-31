<?php

namespace App\Modules\Translations\Models;

use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use Database\Factories\AiTranslationBatchItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * One translation request inside a provider batch. While pending, its key and
 * language count as in flight, so no other batch picks them up.
 *
 * source_value_id, source_context_hash and target_version are captured when the
 * prompt is built: a newer source is translated again, a newer target is kept.
 *
 * @property int $id
 * @property int $ai_translation_batch_id
 * @property int|null $request_leader_id Leader item ID for micro-batched multi-key requests, or null for solo requests.
 * @property int|null $translation_key_id
 * @property int|null $project_id
 * @property int|null $team_id
 * @property int|null $source_value_id
 * @property string|null $source_context_hash
 * @property int|null $answered_question_id The answered question the prompt contained.
 * @property int $target_version
 * @property bool $force_retranslate
 * @property AiTranslationBatchItemStatus $status
 * @property int|null $ai_usage_record_id The usage row of this request; links its spend hold to what it cost.
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AiTranslationBatchItem extends Model
{
    /**
     * @use HasFactory<AiTranslationBatchItemFactory>
     */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ai_translation_batch_id',
        'request_leader_id',
        'translation_key_id',
        'project_id',
        'team_id',
        'source_value_id',
        'source_context_hash',
        'answered_question_id',
        'target_version',
        'force_retranslate',
        'status',
        'ai_usage_record_id',
    ];

    protected static function newFactory(): AiTranslationBatchItemFactory
    {
        return AiTranslationBatchItemFactory::new();
    }

    private static ?bool $supportsMicroBatching = null;

    private static ?bool $supportsForceRetranslate = null;

    /**
     * Whether the request_leader_id column is present (guards zero-downtime deploys
     * where ai-worker boots before api finishes running migrations).
     */
    public static function supportsMicroBatching(): bool
    {
        if (self::$supportsMicroBatching === true) {
            return true;
        }

        $hasColumn = Schema::hasColumn('ai_translation_batch_items', 'request_leader_id');
        if ($hasColumn) {
            self::$supportsMicroBatching = true;
        }

        return $hasColumn;
    }

    public static function supportsForceRetranslate(): bool
    {
        if (self::$supportsForceRetranslate === true) {
            return true;
        }

        $hasColumn = Schema::hasColumn('ai_translation_batch_items', 'force_retranslate');
        if ($hasColumn) {
            self::$supportsForceRetranslate = true;
        }

        return $hasColumn;
    }

    public static function resetMicroBatchingSchemaCache(): void
    {
        self::$supportsMicroBatching = null;
        self::$supportsForceRetranslate = null;
    }

    /**
     * Whether this item owns the provider request (and spend hold) for itself or its micro-batch group.
     */
    public function isRequestLeader(): bool
    {
        return $this->request_leader_id === null || $this->request_leader_id === $this->id;
    }

    /**
     * Whether this item is part of a multi-key micro-batch request.
     */
    public function isMicroBatched(): bool
    {
        return $this->request_leader_id !== null;
    }

    /**
     * The spend reservation key that holds this item's cost until it is recorded.
     */
    public function spendKey(): string
    {
        return 'batch-item:'.$this->id;
    }

    /**
     * The request's ID inside its provider batch. It is keyed by the batch's random
     * submission token, so another installation sharing the provider account never
     * sends the same IDs, and a lookup that matches them has found this batch.
     * Batches created before the token existed keep their plain IDs.
     */
    public function customId(): string
    {
        $token = $this->batch->submission_token ?? null;

        return $token === null
            ? 'item-'.$this->id
            : 'item-'.$this->id.'-'.substr(hash_hmac('sha256', (string) $this->id, $token), 0, 32);
    }

    /**
     * @return BelongsTo<AiTranslationBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(AiTranslationBatch::class, 'ai_translation_batch_id');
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
            'status' => AiTranslationBatchItemStatus::class,
            'request_leader_id' => 'integer',
            'source_value_id' => 'integer',
            'answered_question_id' => 'integer',
            'target_version' => 'integer',
            'force_retranslate' => 'boolean',
        ];
    }
}
