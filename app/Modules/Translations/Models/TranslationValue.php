<?php

namespace App\Modules\Translations\Models;

use App\Modules\Projects\Services\LanguageTokenService;
use App\Traits\HasPublicId;
use Database\Factories\TranslationValueFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @mixin IdeHelperTranslationValue
 */
class TranslationValue extends Model
{
    /**
     * @use HasFactory<TranslationValueFactory>
     * @use HasPublicId<TranslationValue>
     */
    use HasFactory, HasPublicId;

    protected static function newFactory(): TranslationValueFactory
    {
        return TranslationValueFactory::new();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_ai_translation' => 'boolean',
            'answered_question_id' => 'integer',
            'created_with_question_id' => 'integer',
            'source_value_id' => 'integer',
        ];
    }

    /**
     * Get the translation key that owns this value.
     *
     * @return BelongsTo<TranslationKey, $this>
     */
    public function translationKey(): BelongsTo
    {
        return $this->belongsTo(TranslationKey::class);
    }

    /**
     * @return Attribute<string, string>
     */
    protected function languageCode(): Attribute
    {
        return Attribute::make(
            get: static fn (string $value): string => app(LanguageTokenService::class)->normalizeTokenOrLanguage($value),
            set: static fn (string $value): string => app(LanguageTokenService::class)->normalizeTokenOrLanguage($value),
        );
    }
}
