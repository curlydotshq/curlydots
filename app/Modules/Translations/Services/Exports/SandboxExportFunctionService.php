<?php

namespace App\Modules\Translations\Services\Exports;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SandboxExportFunctionService
{
    /**
     * @param  array<string, string>  $translationData
     * @return list<array{filename: string, content: string}>
     */
    public function execute(string $transformerCode, array $translationData, string $outputLanguage): array
    {
        $trimmedTransformer = trim($transformerCode);
        if ($trimmedTransformer === '') {
            throw new RuntimeException('CDN output transformer cannot be empty.');
        }

        if (! preg_match('/function\s+getOutputFiles\s*\(/', $trimmedTransformer)) {
            throw new RuntimeException('CDN output transformer must define function getOutputFiles(translationData, outputLanguage).');
        }

        $response = $this->executeInSandbox(
            functionBody: $this->buildFunctionBody($trimmedTransformer),
            translationData: $translationData,
            outputLanguage: $outputLanguage,
        );

        return $this->parseOutputFiles($response->json());
    }

    /**
     * @param  array<string, string>  $translationData
     *
     * @throws RuntimeException
     */
    private function executeInSandbox(
        string $functionBody,
        array $translationData,
        string $outputLanguage,
    ): Response {
        $executeUrl = (string) config('sandbox.execute_url', 'http://sandbox:8080/execute');
        $timeout = (int) config('sandbox.timeout', 5);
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
                    'translationData' => $translationData,
                    'outputLanguage' => $outputLanguage,
                ])
                ->throw();
        } catch (ConnectionException $exception) {
            throw new RuntimeException('CDN output transformer request failed. Sandbox service is unavailable.', 0, $exception);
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
                $message = sprintf('CDN output transformer execution failed: %s', $errorMessage);

                if ($stderr !== null && $stderr !== '') {
                    $message .= sprintf(' (%s)', $this->truncateStderr($stderr));
                }

                throw new RuntimeException($message, 0, $exception);
            }

            throw new RuntimeException(sprintf('CDN output transformer request failed with status %d.', $status), 0, $exception);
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

const outputFiles = getOutputFiles(translationData, outputLanguage);
return outputFiles;
TS;
    }

    /**
     * @return list<array{filename: string, content: string}>
     */
    private function parseOutputFiles(mixed $payload): array
    {
        if (! is_array($payload)) {
            throw new RuntimeException('CDN output transformer must return an array of output files.');
        }

        $outputFiles = [];

        foreach ($payload as $index => $entry) {
            if (! is_array($entry)) {
                throw new RuntimeException(sprintf('CDN output transformer returned an invalid file entry at index %d.', $index));
            }

            $filename = $entry['filename'] ?? null;
            $content = $entry['content'] ?? null;

            if (! is_string($filename) || trim($filename) === '') {
                throw new RuntimeException(sprintf('CDN output transformer file entry %d is missing a valid filename.', $index));
            }

            if (! is_string($content)) {
                throw new RuntimeException(sprintf('CDN output transformer file entry %d is missing valid content.', $index));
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
            throw new RuntimeException(sprintf('CDN output transformer file entry %d contains an invalid filename.', $index));
        }

        $normalized = str_replace('\\', '/', trim($filename));

        if (str_starts_with($normalized, '/')) {
            throw new RuntimeException(sprintf('CDN output transformer file entry %d must use a relative filename.', $index));
        }

        $segments = explode('/', $normalized);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException(sprintf('CDN output transformer file entry %d contains an unsafe filename.', $index));
            }
        }

        return $normalized;
    }
}
