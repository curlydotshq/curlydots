<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;

/**
 * The model stopped at its own output limit, so the translation may be incomplete. It is
 * recorded (the provider charged for it), not billed and not retried: the same
 * request would be cut off again.
 */
class AiOutputTruncatedException extends RuntimeException
{
    public function __construct(public readonly ?int $translationKeyId = null, public readonly ?string $targetLanguage = null)
    {
        parent::__construct($translationKeyId === null
            ? 'AI translation was cut off by the model\'s output limit.'
            : "AI translation of key [{$translationKeyId}] into [{$targetLanguage}] was cut off by the model's output limit.");
    }
}
