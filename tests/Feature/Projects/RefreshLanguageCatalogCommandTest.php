<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

function languageCatalogOutputPath(string $suffix): string
{
    return storage_path('framework/testing/language-catalog-'.$suffix.'.php');
}

afterEach(function (): void {
    $paths = [
        languageCatalogOutputPath('mock'),
        languageCatalogOutputPath('live'),
        languageCatalogOutputPath('production'),
    ];

    foreach ($paths as $path) {
        if (File::exists($path)) {
            File::delete($path);
        }
    }
});

test('language catalog refresh uses the mock registry by default', function (): void {
    config()->set('external_services.mode', null);
    config()->set('external_services.language_catalog.output_path', languageCatalogOutputPath('mock'));

    Http::preventStrayRequests();

    $exitCode = Artisan::call('projects:refresh-language-catalog', ['--no-interaction' => true]);

    expect($exitCode)->toBe(0);

    $catalog = require languageCatalogOutputPath('mock');

    expect($catalog['registry_file_date'])->toBe('2025-01-01')
        ->and($catalog['entries'])->toBeArray()
        ->and(collect($catalog['entries'])->contains(fn (array $entry): bool => $entry['tag'] === 'en'))->toBeTrue();
});

test('language catalog refresh uses the live http source when explicitly enabled', function (): void {
    config()->set('external_services.mode', 'live');
    config()->set('external_services.language_catalog.output_path', languageCatalogOutputPath('live'));

    Http::fake([
        'https://example.test/iana-registry' => Http::response(<<<'REGISTRY'
File-Date: 2025-02-01
%%
Type: language
Subtag: en
Description: English
REGISTRY, 200, ['Content-Type' => 'text/plain']),
    ]);

    $exitCode = Artisan::call('projects:refresh-language-catalog', [
        '--source-url' => 'https://example.test/iana-registry',
        '--no-interaction' => true,
    ]);

    expect($exitCode)->toBe(0);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/iana-registry');

    $catalog = require languageCatalogOutputPath('live');

    expect($catalog['registry_file_date'])->toBe('2025-02-01')
        ->and(collect($catalog['entries'])->contains(fn (array $entry): bool => $entry['tag'] === 'en'))->toBeTrue();
});

test('language catalog refresh does not use the mock registry in production even when mock mode is configured', function (): void {
    config()->set('app.env', 'production');
    config()->set('external_services.mode', 'mock');
    config()->set('external_services.language_catalog.output_path', languageCatalogOutputPath('production'));

    Http::fake([
        'https://example.test/iana-registry' => Http::response(<<<'REGISTRY'
File-Date: 2025-03-01
%%
Type: language
Subtag: en
Description: English
REGISTRY, 200, ['Content-Type' => 'text/plain']),
    ]);

    $exitCode = Artisan::call('projects:refresh-language-catalog', [
        '--source-url' => 'https://example.test/iana-registry',
        '--no-interaction' => true,
    ]);

    expect($exitCode)->toBe(0);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.test/iana-registry');

    $catalog = require languageCatalogOutputPath('production');

    expect($catalog['registry_file_date'])->toBe('2025-03-01')
        ->and(collect($catalog['entries'])->contains(fn (array $entry): bool => $entry['tag'] === 'en'))->toBeTrue();
});
