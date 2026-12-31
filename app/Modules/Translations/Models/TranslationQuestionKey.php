<?php

namespace App\Modules\Translations\Models;

use Database\Factories\TranslationQuestionKeyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A key a question covers, tied to the source text it was asked about. There is one
 * row per key and source text, so several languages cannot ask about it twice.
 *
 * @property int $id
 * @property int $translation_question_id
 * @property int $translation_key_id
 * @property int $source_value_id
 * @property list<string> $language_codes The target languages that asked.
 * @property int $top_likelihood The model's percentage for its best guess, the lowest of all languages that asked.
 * @property bool $is_excluded Whether the answer does not apply to this key.
 */
class TranslationQuestionKey extends Model
{
    /** @use HasFactory<TranslationQuestionKeyFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'translation_question_id',
        'translation_key_id',
        'source_value_id',
        'language_codes',
        'top_likelihood',
        'is_excluded',
    ];

    protected static function newFactory(): TranslationQuestionKeyFactory
    {
        return TranslationQuestionKeyFactory::new();
    }

    /**
     * @return BelongsTo<TranslationQuestion, $this>
     */
    public function question(): BelongsTo
    {
        return $this->belongsTo(TranslationQuestion::class, 'translation_question_id');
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'language_codes' => 'array',
            'top_likelihood' => 'integer',
            'is_excluded' => 'boolean',
        ];
    }
}
