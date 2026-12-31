<?php

namespace App\Modules\Translations\Services;

use App\Modules\Projects\Services\LanguageTokenService;

class NounExtractionService
{
    public function __construct(
        private LanguageTokenService $languageTokenService,
        private LocalTermExtractor $localTermExtractor,
    ) {}

    /**
     * The extractor cannot tell nouns from other words, so this returns every meaningful word.
     *
     * @return list<string>
     */
    public function extract(string $text, string $language): array
    {
        return $this->localTermExtractor->extract($text, $this->languageTokenService->bcp47Tag($language));
    }
}
