<?php

use App\Modules\Translations\Services\Exports\SandboxExportFunctionService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('sandbox.execute_url', 'http://sandbox:8080/execute');
    Http::preventStrayRequests();
});

test('sandbox export function service executes transformer and parses output files', function () {
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            [
                'filename' => 'translations/en.json',
                'content' => '{"hello":"Hello"}',
            ],
        ], 200),
    ]);

    $outputFiles = app(SandboxExportFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getOutputFiles(
  translationData: Record<string, string>,
  outputLanguage: string,
): { filename: string; content: string }[] {
  return [{
    filename: `translations/${outputLanguage}.json`,
    content: JSON.stringify(translationData),
  }];
}
TS,
        translationData: ['hello' => 'Hello'],
        outputLanguage: 'en',
    );

    expect($outputFiles)->toBe([
        [
            'filename' => 'translations/en.json',
            'content' => '{"hello":"Hello"}',
        ],
    ]);

    Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
        $payload = $request->data();

        return $request->url() === 'http://sandbox:8080/execute'
            && isset($payload['functionBody'])
            && is_string($payload['functionBody'])
            && str_contains($payload['functionBody'], 'function getOutputFiles')
            && str_contains($payload['functionBody'], 'const outputFiles = getOutputFiles(translationData, outputLanguage);');
    });
});

test('sandbox export function service rejects transformers without get output files function', function () {
    expect(fn () => app(SandboxExportFunctionService::class)->execute(
        transformerCode: 'const x = 1;',
        translationData: ['hello' => 'Hello'],
        outputLanguage: 'en',
    ))->toThrow(RuntimeException::class, 'CDN output transformer must define function getOutputFiles(translationData, outputLanguage).');
});

test('sandbox export function service surfaces sandbox execution errors', function () {
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            'error' => 'Execution failed',
        ], 500),
    ]);

    expect(fn () => app(SandboxExportFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getOutputFiles(
  translationData: Record<string, string>,
  outputLanguage: string,
): { filename: string; content: string }[] {
  return [];
}
TS,
        translationData: ['hello' => 'Hello'],
        outputLanguage: 'en',
    ))->toThrow(RuntimeException::class, 'CDN output transformer execution failed: Execution failed');
});

test('sandbox export function service surfaces sandbox request body limit errors', function () {
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            'error' => 'Request body too large (max 1048576 bytes)',
        ], 413),
    ]);

    expect(fn () => app(SandboxExportFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getOutputFiles(
  translationData: Record<string, string>,
  outputLanguage: string,
): { filename: string; content: string }[] {
  return [];
}
TS,
        translationData: ['hello' => 'Hello'],
        outputLanguage: 'en',
    ))->toThrow(RuntimeException::class, 'CDN output transformer execution failed: Request body too large (max 1048576 bytes)');
});

test('sandbox export function service rejects unsafe output filenames', function () {
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            [
                'filename' => '../escape.json',
                'content' => '{}',
            ],
        ], 200),
    ]);

    expect(fn () => app(SandboxExportFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getOutputFiles(
  translationData: Record<string, string>,
  outputLanguage: string,
): { filename: string; content: string }[] {
  return [{
    filename: "../escape.json",
    content: "{}",
  }];
}
TS,
        translationData: ['hello' => 'Hello'],
        outputLanguage: 'en',
    ))->toThrow(RuntimeException::class, 'CDN output transformer file entry 0 contains an unsafe filename.');
});

test('sandbox export function service uses the configured orb endpoint', function (): void {
    config()->set('sandbox.execute_url', 'http://127.0.0.1:8080/execute');
    Http::fake([
        'http://127.0.0.1:8080/execute' => Http::response([['filename' => 'en.json', 'content' => '{}']]),
    ]);
    $files = app(SandboxExportFunctionService::class)->execute(
        transformerCode: 'function getOutputFiles(translationData, outputLanguage) { return []; }',
        translationData: [],
        outputLanguage: 'en',
    );
    expect($files)->toBe([['filename' => 'en.json', 'content' => '{}']]);
    Http::assertSent(fn (\Illuminate\Http\Client\Request $request): bool => $request->url() === 'http://127.0.0.1:8080/execute');
});

test('sandbox export function service sends bearer token when auth token is configured', function () {
    config()->set('sandbox.auth_token', 'test-sandbox-secret');
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ], 200),
    ]);

    app(SandboxExportFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getOutputFiles(translationData: Record<string, string>, outputLanguage: string) {
  return [{ filename: `translations/${outputLanguage}.json`, content: JSON.stringify(translationData) }];
}
TS,
        translationData: ['hello' => 'Hello'],
        outputLanguage: 'en',
    );

    Http::assertSent(fn (\Illuminate\Http\Client\Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-sandbox-secret'));
});

test('sandbox export function service omits authorization header when auth token is empty', function () {
    config()->set('sandbox.auth_token', '');
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ], 200),
    ]);

    app(SandboxExportFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getOutputFiles(translationData: Record<string, string>, outputLanguage: string) {
  return [{ filename: `translations/${outputLanguage}.json`, content: JSON.stringify(translationData) }];
}
TS,
        translationData: ['hello' => 'Hello'],
        outputLanguage: 'en',
    );

    Http::assertSent(fn (\Illuminate\Http\Client\Request $request): bool => ! $request->hasHeader('Authorization'));
});
