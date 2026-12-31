<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;
use Throwable;

class TranslationKeyBatchFailureException extends RuntimeException
{
    public function __construct(
        private int $translationKeyId,
        private string $targetLanguage,
        private string $defaultLanguage,
        Throwable $previous,
    ) {
        parent::__construct(
            sprintf('Batch translation failed for translation key %d.', $translationKeyId),
            0,
            $previous,
        );
    }

    public function translationKeyId(): int
    {
        return $this->translationKeyId;
    }

    public function targetLanguage(): string
    {
        return $this->targetLanguage;
    }

    public function defaultLanguage(): string
    {
        return $this->defaultLanguage;
    }
}
