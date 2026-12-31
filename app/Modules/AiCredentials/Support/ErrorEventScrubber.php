<?php

namespace App\Modules\AiCredentials\Support;

use Illuminate\Database\QueryException;
use PDOException;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Stacktrace;
use Throwable;

/**
 * Last stop of every error report before it leaves the application. Removes provider
 * keys, database values (which can be customer texts or email addresses), request
 * headers, cookies, bodies and query strings, and the variables of stack frames.
 */
final class ErrorEventScrubber
{
    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        $redactor = app(SecretRedactor::class);
        $throwable = $hint?->exception;

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue($redactor->redact(self::describe($throwable, $exception->getValue())));
            self::dropVariables($exception->getStacktrace());
            $throwable = $throwable?->getPrevious();
        }

        self::dropVariables($event->getStacktrace());

        if ($event->getMessage() !== null) {
            $event->setMessage($redactor->redact($event->getMessageFormatted() ?? $event->getMessage()));
        }

        $request = $event->getRequest();
        $event->setRequest(array_filter([
            'method' => $request['method'] ?? null,
            'url' => isset($request['url']) ? $redactor->redact(strtok($request['url'], '?#') ?: '') : null,
        ]));

        $event->setExtra($redactor->redactArray($event->getExtra()));
        $event->setTags($redactor->redactArray($event->getTags()));
        $event->setBreadcrumb([]);

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, $redactor->redactArray($context));
        }

        return $event;
    }

    /**
     * Laravel writes the bound values into the message of a failed query, and the
     * database repeats them in its own message, such as for a duplicate entry.
     */
    private static function describe(?Throwable $throwable, string $message): string
    {
        return match (true) {
            $throwable instanceof QueryException => "SQLSTATE[{$throwable->getCode()}] {$throwable->getSql()}",
            $throwable instanceof PDOException => "SQLSTATE[{$throwable->getCode()}]",
            default => $message,
        };
    }

    private static function dropVariables(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
        }
    }
}
