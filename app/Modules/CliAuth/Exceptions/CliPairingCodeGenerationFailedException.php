<?php

namespace App\Modules\CliAuth\Exceptions;

use RuntimeException;

class CliPairingCodeGenerationFailedException extends RuntimeException
{
    public function __construct(
        private int $maxAttempts,
    ) {
        parent::__construct(
            "Unable to generate a unique CLI pairing code after {$maxAttempts} attempts.",
        );
    }

    public function maxAttempts(): int
    {
        return $this->maxAttempts;
    }
}
