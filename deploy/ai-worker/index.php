<?php

declare(strict_types=1);

/**
 * Minimal HTTP entrypoint for the isolated ai-worker environment on Laravel Cloud.
 *
 * Intentionally does NOT boot Laravel, touch the database, or read any AI credentials.
 * - GET /up     -> 200 OK (Laravel Cloud startup / readiness probe)
 * - POST /wake  -> 204 No Content when authenticated with HMAC-SHA256 + fresh timestamp
 * - Everything else -> 404 Not Found
 */
function readAiWorkerWakeSecret(?string $envFilePath = null): string
{
    $secret = getenv('AI_WORKER_WAKE_SECRET');
    if (is_string($secret) && trim($secret) !== '') {
        return trim($secret);
    }

    foreach ([$_SERVER['AI_WORKER_WAKE_SECRET'] ?? null, $_ENV['AI_WORKER_WAKE_SECRET'] ?? null] as $candidate) {
        if (is_string($candidate) && trim($candidate) !== '') {
            return trim($candidate);
        }
    }

    $path = $envFilePath ?? dirname(__DIR__).'/.env';
    if (! is_file($path) || ! is_readable($path)) {
        return '';
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return '';
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        if (str_starts_with($trimmed, 'export ')) {
            $trimmed = ltrim(substr($trimmed, 7));
        }

        if (! str_starts_with($trimmed, 'AI_WORKER_WAKE_SECRET=')) {
            continue;
        }

        $value = trim(substr($trimmed, strlen('AI_WORKER_WAKE_SECRET=')));
        if (
            strlen($value) >= 2
            && (
                ($value[0] === '"' && $value[strlen($value) - 1] === '"')
                || ($value[0] === "'" && $value[strlen($value) - 1] === "'")
            )
        ) {
            $value = substr($value, 1, -1);
        }

        return trim($value);
    }

    return '';
}

function handleAiWorkerHttpRequest(
    string $method,
    string $requestUri,
    string $timestampHeader,
    string $signatureHeader,
    string $secret,
    ?int $now = null,
): int {
    $path = (string) (parse_url($requestUri, PHP_URL_PATH) ?? '');

    if ($method === 'GET' && $path === '/up') {
        return 200;
    }

    if ($method !== 'POST' || $path !== '/wake') {
        return 404;
    }

    $secret = trim($secret);
    if (strlen($secret) < 32) {
        return 404;
    }

    if (preg_match('/\A\d{10,13}\z/', $timestampHeader) !== 1) {
        return 404;
    }

    $timestamp = (int) $timestampHeader;
    $currentTime = $now ?? time();

    if (abs($currentTime - $timestamp) > 60) {
        return 404;
    }

    if (preg_match('/\A[a-fA-F0-9]{64}\z/', $signatureHeader) !== 1) {
        return 404;
    }

    $expected = hash_hmac('sha256', "POST\n/wake\n{$timestampHeader}", $secret);

    return hash_equals($expected, strtolower($signatureHeader)) ? 204 : 404;
}

if (! defined('CURLYDOTS_AI_WORKER_TESTING')) {
    $status = handleAiWorkerHttpRequest(
        strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
        (string) ($_SERVER['REQUEST_URI'] ?? '/'),
        trim((string) ($_SERVER['HTTP_X_WAKE_TIMESTAMP'] ?? '')),
        trim((string) ($_SERVER['HTTP_X_WAKE_SIGNATURE'] ?? '')),
        readAiWorkerWakeSecret(),
    );

    http_response_code($status);
    header('Cache-Control: no-store');
}
