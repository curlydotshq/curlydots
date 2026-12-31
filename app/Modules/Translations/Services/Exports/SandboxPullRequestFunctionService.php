<?php

namespace App\Modules\Translations\Services\Exports;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SandboxPullRequestFunctionService
{
    /**
     * @param  array<string, array<string, string>>  $translationsByLanguage
     * @param  array<string, mixed>  $metadata
     * @return list<array{filename: string, content: string}>
     */
    public function execute(string $transformerCode, array $translationsByLanguage, array $metadata): array
    {
        $trimmedTransformer = trim($transformerCode);
        if ($trimmedTransformer === '') {
            throw new RuntimeException('Pull request output transformer cannot be empty.');
        }

        if (! preg_match('/function\s+getPullRequestFiles\s*\(/', $trimmedTransformer)) {
            throw new RuntimeException('Pull request output transformer must define function getPullRequestFiles(translationsByLanguage, metadata).');
        }

        $response = $this->executeInSandbox(
            functionBody: $this->buildFunctionBody($trimmedTransformer),
            payload: [
                'translationsByLanguageJson' => json_encode($translationsByLanguage, JSON_THROW_ON_ERROR),
                'metadataJson' => json_encode($metadata, JSON_THROW_ON_ERROR),
            ],
        );

        return $this->parseOutputFiles($response->json());
    }

    /**
     * @param  array<string, string>  $payload
     *
     * @throws RuntimeException
     */
    private function executeInSandbox(string $functionBody, array $payload): \Illuminate\Http\Client\Response
    {
        $executeUrl = (string) config('sandbox.execute_url');
        $timeout = (int) config('sandbox.timeout');
        $authToken = trim((string) config('sandbox.auth_token', ''));

        try {
            $request = Http::timeout($timeout)
                ->acceptJson()
                ->asJson();

            if ($authToken !== '') {
                $request = $request->withToken($authToken);
            }

            return $request
                ->post($executeUrl, [
                    'functionBody' => $functionBody,
                    'translationData' => $payload,
                    'outputLanguage' => 'en',
                ])
                ->throw();
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Pull request output transformer request failed. Sandbox service is unavailable.', 0, $exception);
        } catch (RequestException $exception) {
            $status = $exception->response->status();
            $payload = $exception->response->json();

            $errorMessage = null;
            $stderr = null;
            if (is_array($payload) && isset($payload['error']) && is_string($payload['error'])) {
                $errorMessage = $payload['error'];
            }
            if (is_array($payload) && isset($payload['stderr']) && is_string($payload['stderr'])) {
                $stderr = trim($payload['stderr']);
            }

            if ($errorMessage !== null && $errorMessage !== '') {
                $message = sprintf('Pull request output transformer execution failed: %s', $errorMessage);

                if ($stderr !== null && $stderr !== '') {
                    $message .= sprintf(' (%s)', $this->truncateStderr($stderr));
                }

                throw new RuntimeException($message, 0, $exception);
            }

            throw new RuntimeException(sprintf('Pull request output transformer request failed with status %d.', $status), 0, $exception);
        }
    }

    private function truncateStderr(string $stderr): string
    {
        $firstLine = explode("\n", $stderr)[0];

        if (mb_strlen($firstLine) <= 240) {
            return $firstLine;
        }

        return mb_substr($firstLine, 0, 240).'...';
    }

    private function buildFunctionBody(string $transformerCode): string
    {
        return <<<TS
{$transformerCode}

const translationsByLanguage = JSON.parse(translationData.translationsByLanguageJson ?? '{}');
const metadata = JSON.parse(translationData.metadataJson ?? '{}');
const outputFiles = getPullRequestFiles(translationsByLanguage, metadata);
return outputFiles;
TS;
    }

    /**
     * @return list<array{filename: string, content: string}>
     */
    private function parseOutputFiles(mixed $payload): array
    {
        if (! is_array($payload)) {
            throw new RuntimeException('Pull request output transformer must return an array of output files.');
        }

        $outputFiles = [];

        foreach ($payload as $index => $entry) {
            if (! is_array($entry)) {
                throw new RuntimeException(sprintf('Pull request output transformer returned an invalid file entry at index %d.', $index));
            }

            $filename = $entry['filename'] ?? null;
            $content = $entry['content'] ?? null;

            if (! is_string($filename) || trim($filename) === '') {
                throw new RuntimeException(sprintf('Pull request output transformer file entry %d is missing a valid filename.', $index));
            }

            if (! is_string($content)) {
                throw new RuntimeException(sprintf('Pull request output transformer file entry %d is missing valid content.', $index));
            }

            $normalizedFilename = $this->normalizeAndValidateFilename($filename, $index);

            $outputFiles[] = [
                'filename' => $normalizedFilename,
                'content' => $content,
            ];
        }

        return $outputFiles;
    }

    private function normalizeAndValidateFilename(string $filename, int|string $index): string
    {
        if (str_contains($filename, "\0")) {
            throw new RuntimeException(sprintf('Pull request output transformer file entry %d contains an invalid filename.', $index));
        }

        $normalized = str_replace('\\', '/', trim($filename));

        if (str_starts_with($normalized, '/')) {
            throw new RuntimeException(sprintf('Pull request output transformer file entry %d must use a relative filename.', $index));
        }

        $segments = explode('/', $normalized);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException(sprintf('Pull request output transformer file entry %d contains an unsafe filename.', $index));
            }
        }

        return $normalized;
    }
}
