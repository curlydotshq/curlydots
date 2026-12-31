<?php

namespace App\Modules\AiCredentials\Logging;

use App\Modules\AiCredentials\Support\SecretRedactor;
use Illuminate\Log\Logger;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Logger as MonologLogger;
use Monolog\LogRecord;
use Throwable;

/**
 * Makes a logger redact provider keys. RedactingLogManager applies it to every
 * logger the application creates, so no channel has to opt in.
 *
 * Records are redacted before any handler sees them, because not every handler
 * writes what its formatter returns (Slack attachments are built from the record
 * itself). The formatted output is redacted once more as a second line of defense.
 */
class RedactSecretsInLogs
{
    public function __construct(private readonly SecretRedactor $redactor) {}

    /**
     * Call before anything else adds processors: Monolog runs the processor that
     * was added first last, so this one sees what every other processor added.
     */
    public function redactRecords(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof MonologLogger) {
            $monolog->pushProcessor($this->redactRecord(...));
        }
    }

    public function redactFormattedOutput(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if (! $monolog instanceof MonologLogger) {
            return;
        }

        foreach ($monolog->getHandlers() as $handler) {
            if (! $handler instanceof FormattableHandlerInterface) {
                continue;
            }

            $formatter = $handler->getFormatter();

            if (! $formatter instanceof RedactingFormatter) {
                $handler->setFormatter(new RedactingFormatter($formatter, $this->redactor));
            }
        }
    }

    private function redactRecord(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->redactor->redact($record->message),
            context: $this->redactValues($record->context),
            extra: $this->redactValues($record->extra),
        );
    }

    /**
     * Exceptions stay exceptions, with their messages rewritten, so formatters can
     * still print their stack traces. Every other object is reduced to what a
     * formatter would print of it, and that is redacted.
     *
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private function redactValues(array $values): array
    {
        return array_map(function (mixed $value): mixed {
            if (is_string($value)) {
                return $this->redactor->redact($value);
            }

            if (is_array($value)) {
                return $this->redactValues($value);
            }

            if ($value instanceof Throwable) {
                $this->redactor->redactThrowable($value);

                return $value;
            }

            if (is_object($value)) {
                $normalized = (new NormalizerFormatter)->normalizeValue($value);

                return is_array($normalized) ? $this->redactValues($normalized) : $this->redactValues([$normalized])[0];
            }

            return $value;
        }, $values);
    }
}
