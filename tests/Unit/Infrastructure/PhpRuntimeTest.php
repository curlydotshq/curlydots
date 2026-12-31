<?php

use Symfony\Component\Yaml\Yaml;

test('application images use their pinned PHP versions on bookworm', function (string $dockerfile, string $expectedBase): void {
    $lines = file(base_path($dockerfile), FILE_IGNORE_NEW_LINES);

    expect($lines)->toContain($expectedBase);
})->with([
    'development' => ['Dockerfile', 'FROM dunglas/frankenphp:php8.5.12-bookworm'],
    'production' => ['Dockerfile.production', 'FROM dunglas/frankenphp:php8.5.13-bookworm AS base'],
]);

test('all PHP CI jobs use the development runtime version', function (string $workflowFile): void {
    $workflow = Yaml::parseFile(base_path($workflowFile));
    $phpSteps = collect($workflow['jobs'])
        ->flatMap(fn (array $job): array => $job['steps'])
        ->filter(fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'shivammathur/setup-php@'));

    expect($phpSteps)->not->toBeEmpty();

    foreach ($phpSteps as $step) {
        expect($step['with']['php-version'])->toBe('8.5.12');
    }
})->with(['.github/workflows/lint.yml', '.github/workflows/tests.yml']);

test('Composer requires a patched PHP runtime and keeps lock metadata in sync', function (): void {
    $composer = json_decode(file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
    $lock = json_decode(file_get_contents(base_path('composer.lock')), true, flags: JSON_THROW_ON_ERROR);
    $constraint = $composer['require']['php'];

    expect($constraint)->toBe('^8.5.12');
    expect($lock['platform']['php'])->toBe($constraint);
});

test('database TLS options retain the CA certificate on PHP 8.5', function (string $connection, string $certificate): void {
    $originalCertificate = $_ENV['MYSQL_ATTR_SSL_CA'] ?? null;
    $_ENV['MYSQL_ATTR_SSL_CA'] = $certificate;

    try {
        $configuration = require base_path('config/database.php');

        expect($configuration['connections'][$connection]['options'])
            ->toBe($certificate === '' ? [] : [Pdo\Mysql::ATTR_SSL_CA => $certificate]);
    } finally {
        if ($originalCertificate === null) {
            unset($_ENV['MYSQL_ATTR_SSL_CA']);
        } else {
            $_ENV['MYSQL_ATTR_SSL_CA'] = $originalCertificate;
        }
    }
})->with([
    'mysql with TLS' => ['mysql', '/tmp/test-mysql-ca.pem'],
    'mariadb with TLS' => ['mariadb', '/tmp/test-mysql-ca.pem'],
    'mysql without TLS' => ['mysql', ''],
    'mariadb without TLS' => ['mariadb', ''],
]);
