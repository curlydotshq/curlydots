<?php

namespace App\Modules\AiCredentials\Logging;

use App\Modules\AiCredentials\Support\SecretRedactor;
use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * Redacts provider keys from the final text a log handler writes, whatever part of
 * the record they came from: message, context, or a formatted exception.
 */
class RedactingFormatter implements FormatterInterface
{
    public function __construct(
        private readonly FormatterInterface $formatter,
        private readonly SecretRedactor $redactor,
    ) {}

    public function format(LogRecord $record): mixed
    {
        return $this->redactFormatted($this->formatter->format($record));
    }

    /**
     * @param  array<LogRecord>  $records
     */
    public function formatBatch(array $records): mixed
    {
        return $this->redactFormatted($this->formatter->formatBatch($records));
    }

    private function redactFormatted(mixed $formatted): mixed
    {
        return match (true) {
            is_string($formatted) => $this->redactor->redact($formatted),
            is_array($formatted) => $this->redactor->redactArray($formatted),
            default => $formatted,
        };
    }
}
