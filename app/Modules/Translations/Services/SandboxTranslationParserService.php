<?php

namespace App\Modules\Translations\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SandboxTranslationParserService
{
    public function sync(
        string $repository,
        string $baseBranch,
        string $accessToken,
        string $teamSlug,
        string $projectSlug,
        string $apiUrl,
        string $apiToken,
        string $translationsDirectory,
        string $sourceLanguage,
        string $parserFile,
        ?string $idempotencyKey,
        string $extensions,
    ): void {
        $normalizedRepository = trim($repository);
        if (preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $normalizedRepository) !== 1) {
            throw new RuntimeException('GitHub repository must use owner/repo format.');
        }

        $normalizedBaseBranch = trim($baseBranch);
        if ($normalizedBaseBranch === '') {
            throw new RuntimeException('GitHub base branch must not be empty.');
        }

        if (trim($accessToken) === '') {
            throw new RuntimeException('GitHub access token must not be empty.');
        }

        $normalizedApiUrl = trim($apiUrl);
        if ($normalizedApiUrl === '' || trim($apiToken) === '') {
            throw new RuntimeException('CurlyDots API URL and token must not be empty.');
        }

        $normalizedTranslationsDirectory = $this->normalizeRepositoryPath(
            $translationsDirectory,
            'Translations directory',
        );
        $normalizedSourceLanguage = $this->normalizePathSegment($sourceLanguage, 'Source language');
        $normalizedParserFile = trim($parserFile) === ''
            ? null
            : $this->normalizeRepositoryPath($parserFile, 'Parser file');

        $response = $this->executeInSandbox([
            'repository' => $normalizedRepository,
            'baseBranch' => $normalizedBaseBranch,
            'accessToken' => $accessToken,
            'team' => trim($teamSlug),
            'project' => trim($projectSlug),
            'apiUrl' => $normalizedApiUrl,
            'apiToken' => $apiToken,
            'parser' => $normalizedParserFile === null
                ? ['type' => 'node-module']
                : ['type' => 'file', 'path' => $normalizedParserFile],
            'translationsDirectory' => $normalizedTranslationsDirectory,
            'sourceLanguage' => $normalizedSourceLanguage,
            'idempotencyKey' => $idempotencyKey === null ? null : trim($idempotencyKey),
            'extensions' => trim($extensions),
        ], [$accessToken, $apiToken]);

        if ($response->json('status') !== 'completed') {
            throw new RuntimeException('Translation sync sandbox returned an invalid response.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $sensitiveValues
     */
    private function executeInSandbox(array $payload, array $sensitiveValues): \Illuminate\Http\Client\Response
    {
        $parserUrl = trim((string) config('sandbox.parser_url'));
        if ($parserUrl === '') {
            throw new RuntimeException('SANDBOX_PARSER_URL is not configured.');
        }

        $timeout = max(1, (int) config('sandbox.parser_timeout'));
        $authToken = trim((string) config('sandbox.auth_token', ''));

        try {
            $request = Http::timeout($timeout)
                ->acceptJson()
                ->asJson();

            if ($authToken !== '') {
                $request = $request->withToken($authToken);
            }

            return $request
                ->post($parserUrl, $payload)
                ->throw();
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Translation sync request failed. Sandbox service is unavailable.', 0, $exception);
        } catch (RequestException $exception) {
            $responsePayload = $exception->response->json();
            $error = is_array($responsePayload) && is_string($responsePayload['error'] ?? null)
                ? $responsePayload['error']
                : null;
            $stderr = is_array($responsePayload) && is_string($responsePayload['stderr'] ?? null)
                ? trim($responsePayload['stderr'])
                : null;

            if ($error !== null && $error !== '') {
                $message = sprintf('Translation sync execution failed: %s', $this->redact($error, $sensitiveValues));
                if ($stderr !== null && $stderr !== '') {
                    $message .= sprintf(' (%s)', $this->truncateStderr($this->redact($stderr, $sensitiveValues)));
                }

                throw new RuntimeException($message, 0, $exception);
            }

            throw new RuntimeException(sprintf(
                'Translation sync request failed with status %d.',
                $exception->response->status(),
            ), 0, $exception);
        }
    }

    private function normalizeRepositoryPath(string $path, string $label): string
    {
        if (str_contains($path, "\0")) {
            throw new RuntimeException(sprintf('%s contains an invalid null byte.', $label));
        }

        $normalized = str_replace('\\', '/', trim($path));
        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:\//', $normalized) === 1
        ) {
            throw new RuntimeException(sprintf('%s must be a relative path inside the repository checkout.', $label));
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException(sprintf('%s must be a safe relative path inside the repository checkout.', $label));
            }
        }

        return $normalized;
    }

    private function normalizePathSegment(string $value, string $label): string
    {
        $normalized = trim($value);
        if (
            $normalized === ''
            || str_contains($normalized, "\0")
            || str_contains($normalized, '/')
            || str_contains($normalized, '\\')
            || $normalized === '.'
            || $normalized === '..'
        ) {
            throw new RuntimeException(sprintf('%s must be a safe path segment.', $label));
        }

        return $normalized;
    }

    private function truncateStderr(string $stderr): string
    {
        $firstLine = explode("\n", $stderr)[0];

        return mb_strlen($firstLine) <= 240
            ? $firstLine
            : mb_substr($firstLine, 0, 240).'...';
    }

    /**
     * @param  list<string>  $sensitiveValues
     */
    private function redact(string $value, array $sensitiveValues): string
    {
        foreach ($sensitiveValues as $sensitiveValue) {
            if ($sensitiveValue !== '') {
                $value = str_replace($sensitiveValue, '[redacted]', $value);
            }
        }

        return $value;
    }
}
