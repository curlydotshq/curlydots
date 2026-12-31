<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;

/**
 * A provider counted more input tokens than the bound the request's spend hold was
 * priced with. The request is still recorded and charged at its real usage; the
 * report means the bound in AiTranslationRequestFactory::maxInputTokens() needs room.
 */
class AiInputBoundExceededException extends RuntimeException
{
    public function __construct(string $provider, int $inputTokens, int $bound)
    {
        parent::__construct("AI provider [{$provider}] counted {$inputTokens} input tokens, above the held bound of {$bound}.");
    }
}
