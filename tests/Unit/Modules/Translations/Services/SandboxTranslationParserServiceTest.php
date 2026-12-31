<?php

use App\Modules\Translations\Services\SandboxTranslationParserService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Config::set('sandbox.parser_url', 'http://sandbox:8080/sync-repository');
    Config::set('sandbox.parser_timeout', 390);
});

test('it asks the sandbox to clone parse and sync the repository', function (): void {
    Http::fake([
        'http://sandbox:8080/sync-repository' => Http::response([
            'status' => 'completed',
            'translationsCount' => 1,
        ]),
    ]);

    app(SandboxTranslationParserService::class)->sync(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'github_pat_test_123',
        teamSlug: 'acme',
        projectSlug: 'demo',
        apiUrl: 'https://admin.example.test',
        apiToken: 'curlydots_api_token',
        translationsDirectory: 'resources/lang',
        sourceLanguage: 'en',
        parserFile: 'tools/parser.ts',
        idempotencyKey: 'delivery-123',
        extensions: 'ts,tsx,vue',
    );

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'http://sandbox:8080/sync-repository'
            && $request->data()['repository'] === 'octo/example'
            && $request->data()['baseBranch'] === 'main'
            && $request->data()['accessToken'] === 'github_pat_test_123'
            && $request->data()['team'] === 'acme'
            && $request->data()['project'] === 'demo'
            && $request->data()['apiUrl'] === 'https://admin.example.test'
            && $request->data()['apiToken'] === 'curlydots_api_token'
            && $request->data()['parser'] === ['type' => 'file', 'path' => 'tools/parser.ts']
            && $request->data()['translationsDirectory'] === 'resources/lang'
            && $request->data()['sourceLanguage'] === 'en'
            && $request->data()['idempotencyKey'] === 'delivery-123'
            && $request->data()['extensions'] === 'ts,tsx,vue'
            && ! array_key_exists('files', $request->data());
    });
});

test('it uses the sandboxed built in parser when no custom parser is configured', function (): void {
    Http::fake([
        'http://sandbox:8080/sync-repository' => Http::response(['status' => 'completed']),
    ]);

    app(SandboxTranslationParserService::class)->sync(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'github_pat_test_123',
        teamSlug: 'acme',
        projectSlug: 'demo',
        apiUrl: 'https://admin.example.test',
        apiToken: 'curlydots_api_token',
        translationsDirectory: 'resources/lang',
        sourceLanguage: 'en',
        parserFile: '',
        idempotencyKey: null,
        extensions: '',
    );

    Http::assertSent(fn (Request $request): bool => $request->data()['parser'] === ['type' => 'node-module']);
});

test('it rejects repository path traversal before contacting the sandbox', function (): void {
    Http::fake();

    expect(fn () => app(SandboxTranslationParserService::class)->sync(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'github_pat_test_123',
        teamSlug: 'acme',
        projectSlug: 'demo',
        apiUrl: 'https://admin.example.test',
        apiToken: 'curlydots_api_token',
        translationsDirectory: '../translations',
        sourceLanguage: 'en',
        parserFile: '',
        idempotencyKey: null,
        extensions: '',
    ))->toThrow(RuntimeException::class, 'safe relative path');

    Http::assertNothingSent();
});

test('it fails clearly when the sandbox endpoint is not configured', function (): void {
    Config::set('sandbox.parser_url');
    Http::fake();

    expect(fn () => app(SandboxTranslationParserService::class)->sync(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'github_pat_test_123',
        teamSlug: 'acme',
        projectSlug: 'demo',
        apiUrl: 'https://admin.example.test',
        apiToken: 'curlydots_api_token',
        translationsDirectory: 'resources/lang',
        sourceLanguage: 'en',
        parserFile: '',
        idempotencyKey: null,
        extensions: '',
    ))->toThrow(RuntimeException::class, 'SANDBOX_PARSER_URL is not configured');

    Http::assertNothingSent();
});

test('it rejects an incomplete sandbox response', function (): void {
    Http::fake([
        'http://sandbox:8080/sync-repository' => Http::response(['status' => 'pending']),
    ]);

    expect(fn () => app(SandboxTranslationParserService::class)->sync(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'github_pat_test_123',
        teamSlug: 'acme',
        projectSlug: 'demo',
        apiUrl: 'https://admin.example.test',
        apiToken: 'curlydots_api_token',
        translationsDirectory: 'resources/lang',
        sourceLanguage: 'en',
        parserFile: '',
        idempotencyKey: null,
        extensions: '',
    ))->toThrow(RuntimeException::class, 'invalid response');
});

test('it redacts repository and api tokens from sandbox errors', function (): void {
    $accessToken = 'github_pat_must_not_leak';
    $apiToken = 'curlydots_api_must_not_leak';

    Http::fake([
        'http://sandbox:8080/sync-repository' => Http::response([
            'error' => "Sync failed with {$accessToken}",
            'stderr' => "fatal: {$apiToken}",
        ], 500),
    ]);

    $exception = null;
    try {
        app(SandboxTranslationParserService::class)->sync(
            repository: 'octo/example',
            baseBranch: 'main',
            accessToken: $accessToken,
            teamSlug: 'acme',
            projectSlug: 'demo',
            apiUrl: 'https://admin.example.test',
            apiToken: $apiToken,
            translationsDirectory: 'resources/lang',
            sourceLanguage: 'en',
            parserFile: '',
            idempotencyKey: null,
            extensions: '',
        );
    } catch (RuntimeException $caughtException) {
        $exception = $caughtException;
    }

    expect($exception)->not->toBeNull()
        ->and($exception?->getMessage())->toContain('[redacted]')
        ->and($exception?->getMessage())->not->toContain($accessToken)
        ->and($exception?->getMessage())->not->toContain($apiToken);
});

test('it sends bearer token when sandbox auth token is configured', function (): void {
    Config::set('sandbox.auth_token', 'test-parser-sandbox-secret');
    Http::fake([
        'http://sandbox:8080/sync-repository' => Http::response(['status' => 'completed']),
    ]);

    app(SandboxTranslationParserService::class)->sync(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'github_pat_test_123',
        teamSlug: 'acme',
        projectSlug: 'demo',
        apiUrl: 'https://admin.example.test',
        apiToken: 'curlydots_api_token',
        translationsDirectory: 'resources/lang',
        sourceLanguage: 'en',
        parserFile: '',
        idempotencyKey: null,
        extensions: '',
    );

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-parser-sandbox-secret'));
});
