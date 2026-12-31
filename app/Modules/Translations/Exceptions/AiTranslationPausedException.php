<?php

namespace App\Modules\Translations\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AiTranslationPausedException extends ConflictHttpException
{
    public function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }
}
