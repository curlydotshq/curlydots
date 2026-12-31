<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;
use Throwable;

class SkippedTranslationJobDispatchException extends RuntimeException
{
    public function __construct(
        private int $projectId,
        Throwable $previous,
    ) {
        parent::__construct(
            sprintf('Skipping translation job dispatch for project %d because project settings are incomplete.', $projectId),
            0,
            $previous,
        );
    }

    public function projectId(): int
    {
        return $this->projectId;
    }
}
