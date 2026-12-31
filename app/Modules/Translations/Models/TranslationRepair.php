<?php

namespace App\Modules\Translations\Models;

use App\Modules\AiUsage\Enums\AiProcessingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An AI translation that waits for its one correction before it is stored, with
 * everything needed to store it. Its spend key is fixed before the request is sent, so
 * whichever worker picks it up after a crash reuses a paid response instead of paying
 * again. The row is deleted together with storing the final text.
 *
 * @property int $id
 * @property int $project_id
 * @property int $translation_key_id
 * @property string $language_code
 * @property string $source_language
 * @property int $source_value_id The source value the candidate was made from.
 * @property string|null $source_context_hash
 * @property int|null $answered_question_id
 * @property int $target_version The target version the candidate replaces.
 * @property string $candidate
 * @property array{term: string, text: string, answers: list<string>, topLikelihood: int}|null $question
 * @property AiProcessingMode $processing_mode How the candidate was made, and how it is made again when the source changed.
 * @property string $spend_key
 * @property Carbon|null $requested_at When a worker claimed it, just before sending the request.
 * @property Carbon $created_at
 * @property-read TranslationKey|null $translationKey
 */
class TranslationRepair extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'project_id', 'translation_key_id', 'language_code', 'source_language', 'source_value_id', 'source_context_hash', 'answered_question_id',
        'target_version', 'candidate', 'question', 'processing_mode', 'spend_key', 'requested_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source_value_id' => 'integer',
            'answered_question_id' => 'integer',
            'target_version' => 'integer',
            'question' => 'array',
            'processing_mode' => AiProcessingMode::class,
            'requested_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<TranslationKey, $this>
     */
    public function translationKey(): BelongsTo
    {
        return $this->belongsTo(TranslationKey::class);
    }
}
