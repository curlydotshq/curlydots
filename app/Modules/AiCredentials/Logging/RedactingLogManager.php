<?php

namespace App\Modules\AiCredentials\Logging;

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;

/**
 * The application's log manager. Every logger it hands out redacts provider keys:
 * configured channels, stacks, channels built on demand, and the emergency logger
 * Laravel falls back to when a channel cannot be created. A channel cannot be added
 * without redaction, because redaction is not part of any channel's configuration.
 */
class RedactingLogManager extends LogManager
{
    /**
     * @param  string  $name
     * @return Logger
     */
    protected function tap($name, Logger $logger)
    {
        $redaction = $this->app->make(RedactSecretsInLogs::class);
        $redaction->redactRecords($logger);

        $logger = parent::tap($name, $logger);
        $redaction->redactFormattedOutput($logger);

        return $logger;
    }

    /**
     * @return LoggerInterface
     */
    protected function createEmergencyLogger()
    {
        $logger = parent::createEmergencyLogger();

        if ($logger instanceof Logger) {
            $redaction = $this->app->make(RedactSecretsInLogs::class);
            $redaction->redactRecords($logger);
            $redaction->redactFormattedOutput($logger);
        }

        return $logger;
    }
}
