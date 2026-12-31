<?php

namespace App\Modules\Translations\Exceptions;

use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use RuntimeException;

/**
 * Reported when a team's AI translations are skipped because its key cannot be
 * used. The message carries only the team, language and short error code.
 */
class TeamAiCredentialsUnavailableException extends RuntimeException
{
    public function __construct(
        public readonly int $teamId,
        public readonly string $targetLanguage,
        AiCredentialsUnavailableException $previous,
    ) {
        parent::__construct(
            sprintf('Skipped AI translations into %s for team %d: %s.', $targetLanguage, $teamId, $previous->errorCode),
            0,
            $previous,
        );
    }

    public function errorCode(): string
    {
        $previous = $this->getPrevious();

        return $previous instanceof AiCredentialsUnavailableException ? $previous->errorCode : 'credentials_unavailable';
    }
}
