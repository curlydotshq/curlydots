<?php

namespace App\Modules\Translations\Data;

use App\Modules\Translations\Models\TranslationKey;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TranslationKeyData extends Data
{
    /** @var array<int, string> */
    public array $languages;

    /**
     * @param  array<int, string>  $languages
     * @param  list<TranslationQaCountsData>  $qa
     */
    public function __construct(
        public string $id,
        public string $key,
        public int $languages_count,
        array $languages,
        public bool $has_context,
        public ?string $context,
        public ?string $created_at,
        /** @var TranslationQaCountsData[] */
        public array $qa = [],
        public ?string $default_translation = null,
    ) {
        $this->languages = $languages;
    }

    public static function fromModel(TranslationKey $translationKey): self
    {
        return new self(
            id: $translationKey->public_id,
            key: $translationKey->key,
            languages_count: $translationKey->languages_count ?? 0,
            languages: $translationKey->languages ?? [],
            has_context: $translationKey->hasContext(),
            context: $translationKey->context,
            created_at: $translationKey->created_at?->toIso8601String(),
        );
    }

    /**
     * @param  iterable<TranslationKey>  $translationKeys
     * @return DataCollection<int, self>
     */
    public static function collect(mixed $translationKeys, ?string $into = null): DataCollection
    {
        $items = [];
        foreach ($translationKeys as $translationKey) {
            $items[] = self::fromModel($translationKey);
        }

        return new DataCollection(self::class, $items);
    }
}
