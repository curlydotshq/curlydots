<?php

use App\Modules\Translations\Services\Exports\SandboxPullRequestFunctionService;
use Illuminate\Support\Facades\Http;

test('sandbox pull request function service executes transformer and parses output files', function () {
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            [
                'filename' => 'translations/en.json',
                'content' => '{"hello":"Hello"}',
            ],
        ], 200),
    ]);

    $outputFiles = app(SandboxPullRequestFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getPullRequestFiles(
  translationsByLanguage: Record<string, Record<string, string>>,
  metadata: Record<string, unknown>,
): { filename: string; content: string }[] {
  return [{
    filename: `translations/${Object.keys(translationsByLanguage)[0]}.json`,
    content: JSON.stringify(translationsByLanguage.en),
  }];
}
TS,
        translationsByLanguage: ['en' => ['hello' => 'Hello']],
        metadata: ['project' => 'sample'],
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
            && str_contains($payload['functionBody'], 'function getPullRequestFiles')
            && str_contains($payload['functionBody'], 'const outputFiles = getPullRequestFiles(translationsByLanguage, metadata);');
    });
});

test('sandbox pull request function service rejects transformers without pull request function', function () {
    expect(fn () => app(SandboxPullRequestFunctionService::class)->execute(
        transformerCode: 'const x = 1;',
        translationsByLanguage: ['en' => ['hello' => 'Hello']],
        metadata: ['project' => 'sample'],
    ))->toThrow(RuntimeException::class, 'Pull request output transformer must define function getPullRequestFiles(translationsByLanguage, metadata).');
});

test('sandbox pull request function service surfaces sandbox execution errors', function () {
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            'error' => 'Execution failed',
        ], 500),
    ]);

    expect(fn () => app(SandboxPullRequestFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getPullRequestFiles(
  translationsByLanguage: Record<string, Record<string, string>>,
  metadata: Record<string, unknown>,
): { filename: string; content: string }[] {
  return [];
}
TS,
        translationsByLanguage: ['en' => ['hello' => 'Hello']],
        metadata: ['project' => 'sample'],
    ))->toThrow(RuntimeException::class, 'Pull request output transformer execution failed: Execution failed');
});

test('sandbox pull request function service rejects unsafe output filenames', function () {
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            [
                'filename' => '../escape.json',
                'content' => '{}',
            ],
        ], 200),
    ]);

    expect(fn () => app(SandboxPullRequestFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getPullRequestFiles(
  translationsByLanguage: Record<string, Record<string, string>>,
  metadata: Record<string, unknown>,
): { filename: string; content: string }[] {
  return [{ filename: "../escape.json", content: "{}" }];
}
TS,
        translationsByLanguage: ['en' => ['hello' => 'Hello']],
        metadata: ['project' => 'sample'],
    ))->toThrow(RuntimeException::class, 'Pull request output transformer file entry 0 contains an unsafe filename.');
});

test('sandbox pull request function service sends bearer token when auth token is configured', function () {
    config()->set('sandbox.auth_token', 'test-pr-sandbox-secret');
    Http::fake([
        'http://sandbox:8080/execute' => Http::response([
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ], 200),
    ]);

    app(SandboxPullRequestFunctionService::class)->execute(
        transformerCode: <<<'TS'
function getPullRequestFiles(translationsByLanguage: Record<string, Record<string, string>>, metadata: Record<string, unknown>) {
  return [{ filename: 'translations/en.json', content: '{}' }];
}
TS,
        translationsByLanguage: ['en' => ['hello' => 'Hello']],
        metadata: ['project' => 'sample'],
    );

    Http::assertSent(fn (\Illuminate\Http\Client\Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-pr-sandbox-secret'));
});
