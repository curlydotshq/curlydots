<?php

use Symfony\Component\Yaml\Yaml;

test('sandbox image owns the official curlydots cli runtime', function (): void {
    $compose = Yaml::parseFile(base_path('compose.yaml'));
    $dockerfile = file_get_contents(base_path('docker/sandbox/Dockerfile'));

    expect($dockerfile)->not->toBeFalse();
    expect($dockerfile)
        ->toContain('FROM node:22-bookworm-slim AS curlydots-cli')
        ->toContain('ARG CURLYDOTS_CLI_VERSION=')
        ->toContain('npm install -g "@curlydots/cli@${CURLYDOTS_CLI_VERSION}"')
        ->toContain('test -x /usr/bin/setpriv')
        ->toContain('useradd -u 10002 -m -s /usr/sbin/nologin cli-runtime')
        ->toContain('COPY docker/sandbox/*.ts /app/')
        ->toContain('COPY --from=curlydots-cli /opt/curlydots /usr/local/bin/curlydots')
        ->toContain('/opt/curlydots --version')
        ->toContain('/opt/curlydots translations sync --help')
        ->not->toContain('gh');

    expect($compose['services']['sandbox']['build']['context'])->toBe('.')
        ->and($compose['services']['sandbox']['build']['dockerfile'])->toBe('docker/sandbox/Dockerfile');
});

test('CI runs on pull requests targeting master', function (string $file): void {
    $workflow = Yaml::parseFile(base_path(".github/workflows/{$file}"));

    expect($workflow['on']['pull_request']['branches'])->toContain('master');
})->with(['tests.yml', 'lint.yml']);

test('the PHP suite can reach its Redis service from the runner', function (): void {
    $job = Yaml::parseFile(base_path('.github/workflows/tests.yml'))['jobs']['php-tests'];

    expect($job['env']['REDIS_HOST'])->toBe('127.0.0.1');
    expect($job['services']['redis']['ports'])->toContain('6379:6379');
});

test('PHP CI builds the Rust term extractor and fails if tests are skipped', function (): void {
    $job = Yaml::parseFile(base_path('.github/workflows/tests.yml'))['jobs']['php-tests'];
    $commands = implode("\n", array_column($job['steps'], 'run'));

    expect($commands)->toMatch('/cargo build --release --locked.*php artisan test --fail-on-skipped/s');
});

test('PHPStan jobs generate model mixins before analysis', function (string $file, string $job): void {
    $steps = Yaml::parseFile(base_path(".github/workflows/{$file}"))['jobs'][$job]['steps'];
    $commands = implode("\n", array_column($steps, 'run'));

    expect($commands)->toMatch('/ide-helper:models .*--write-mixin.*vendor\/bin\/phpstan/s');
})->with([['tests.yml', 'php-static-analysis'], ['lint.yml', 'quality']]);

test('the vault input page answers nothing but its own page', function (): void {
    expect(file_get_contents(base_path('frontend/nginx.vault.conf')))
        ->toContain('include /etc/nginx/vault-headers.conf;')
        ->toContain('location = /vault-input.html')->toContain('return 404;')->not->toContain('index.html');
});

test('the self-hosted setup runs live without billing and keeps its data services private', function (): void {
    $services = Yaml::parseFile(base_path('selfhost/compose.yaml'))['services'];

    expect(array_keys(array_filter($services, fn (array $service): bool => isset($service['ports']))))->toBe(['web'])
        ->and($services['sandbox']['networks'])->toBe(['sandbox'])
        ->and($services['mysql']['networks'])->toBe(['internal'])
        ->and($services['redis']['networks'])->toBe(['internal']);

    foreach (['app', 'horizon', 'scheduler', 'migrate'] as $name) {
        expect($services[$name]['environment'])->toMatchArray([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'BILLING_ENABLED' => 'false',
            'EXTERNAL_SERVICES_MODE' => 'live',
            'REGISTRATION' => '${REGISTRATION:-invited}',
        ]);
    }

    // Teams choose the contents of published files, which share the app's address
    expect(file_get_contents(base_path('selfhost/nginx.conf')))
        ->toMatch("/location \/cdn\/projects\/ \{[^}]*types \{ application\/json json; \}[^}]*nosniff[^}]*default-src 'none'; sandbox/");

    // The secrets of an installation must not end up in its images
    expect(file(base_path('.dockerignore'), FILE_IGNORE_NEW_LINES))->toContain('selfhost');
});
