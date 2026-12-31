<?php

use App\Enums\ExternalServiceMode;

test('it returns mock mode by default outside production', function (): void {
    config()->set('app.env', 'local');
    config()->set('external_services.mode', null);

    expect(ExternalServiceMode::current())->toBe(ExternalServiceMode::Mock);
});

test('it returns configured live mode outside production', function (): void {
    config()->set('app.env', 'local');
    config()->set('external_services.mode', 'live');

    expect(ExternalServiceMode::current())->toBe(ExternalServiceMode::Live);
});

test('it falls back to mock mode for invalid configuration outside production', function (): void {
    config()->set('app.env', 'local');
    config()->set('external_services.mode', ['invalid']);

    expect(ExternalServiceMode::current())->toBe(ExternalServiceMode::Mock);
});

test('it always returns live mode in production', function (): void {
    config()->set('app.env', 'production');
    config()->set('external_services.mode', 'mock');

    expect(ExternalServiceMode::current())->toBe(ExternalServiceMode::Live);
});
