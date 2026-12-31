<?php

use App\Enums\ExternalServiceMode;
use App\Modules\Translations\Services\Exports\GithubPullRequestService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('external_services.mode', ExternalServiceMode::Live->value);
    Sleep::fake();
});

test('github pull request service creates a commit, branch, and pull request via github rest api', function (): void {
    Http::fake([
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::response([
            'object' => ['sha' => 'base-commit-sha'],
        ], 200),
        'https://api.github.com/repos/octo/example/git/commits/base-commit-sha' => Http::response([
            'tree' => ['sha' => 'base-tree-sha'],
        ], 200),
        'https://api.github.com/repos/octo/example/git/trees' => Http::response([
            'sha' => 'new-tree-sha',
        ], 201),
        'https://api.github.com/repos/octo/example/git/commits' => Http::response([
            'sha' => 'new-commit-sha',
        ], 201),
        'https://api.github.com/repos/octo/example/git/refs' => Http::response([
            'ref' => 'refs/heads/curlydots/demo/20261229',
        ], 201),
        'https://api.github.com/repos/octo/example/pulls' => Http::response([
            'html_url' => 'https://github.com/octo/example/pull/42',
        ], 201),
    ]);

    $result = app(GithubPullRequestService::class)->createPullRequest(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'ghp_secret_token',
        files: [
            ['filename' => 'translations/en.json', 'content' => '{"hello":"Hello"}'],
            ['filename' => 'translations/de.json', 'content' => '{"hello":"Hallo"}'],
        ],
        branchName: 'curlydots/demo/20261229',
        title: 'Update translations',
        body: 'Automated export',
    );

    expect($result)->toBe([
        'status' => 'created',
        'pr_url' => 'https://github.com/octo/example/pull/42',
        'branch' => 'curlydots/demo/20261229',
        'changed_files_count' => 2,
    ]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/octo/example/git/trees'
        && $request->hasHeader('Authorization', 'Bearer ghp_secret_token')
        && count($request['tree']) === 2);
});

test('github pull request service returns noop when tree sha is unchanged', function (): void {
    Http::fake([
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::response([
            'object' => ['sha' => 'base-commit-sha'],
        ], 200),
        'https://api.github.com/repos/octo/example/git/commits/base-commit-sha' => Http::response([
            'tree' => ['sha' => 'same-tree-sha'],
        ], 200),
        'https://api.github.com/repos/octo/example/git/trees' => Http::response([
            'sha' => 'same-tree-sha',
        ], 201),
    ]);

    $result = app(GithubPullRequestService::class)->createPullRequest(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'ghp_secret_token',
        files: [
            ['filename' => 'translations/en.json', 'content' => '{"hello":"Hello"}'],
        ],
        branchName: 'curlydots/demo/20261229',
        title: 'Update translations',
        body: 'Automated export',
    );

    expect($result)->toBe([
        'status' => 'noop',
        'pr_url' => null,
        'branch' => 'main',
        'changed_files_count' => 0,
    ]);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls'));
});

test('github pull request service retries branch creation with numeric suffix on collision', function (): void {
    Http::fake([
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::response([
            'object' => ['sha' => 'base-commit-sha'],
        ], 200),
        'https://api.github.com/repos/octo/example/git/commits/base-commit-sha' => Http::response([
            'tree' => ['sha' => 'base-tree-sha'],
        ], 200),
        'https://api.github.com/repos/octo/example/git/trees' => Http::response([
            'sha' => 'new-tree-sha',
        ], 201),
        'https://api.github.com/repos/octo/example/git/commits' => Http::response([
            'sha' => 'new-commit-sha',
        ], 201),
        'https://api.github.com/repos/octo/example/git/refs' => Http::sequence()
            ->push(['message' => 'Reference already exists'], 422)
            ->push(['ref' => 'refs/heads/curlydots/demo-2'], 201),
        'https://api.github.com/repos/octo/example/pulls' => Http::response([
            'html_url' => 'https://github.com/octo/example/pull/43',
        ], 201),
    ]);

    $result = app(GithubPullRequestService::class)->createPullRequest(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'ghp_secret_token',
        files: [
            ['filename' => 'translations/en.json', 'content' => '{"hello":"Hello"}'],
        ],
        branchName: 'curlydots/demo',
        title: 'Update translations',
        body: 'Automated export',
    );

    expect($result['branch'])->toBe('curlydots/demo-2')
        ->and($result['pr_url'])->toBe('https://github.com/octo/example/pull/43');
});

test('github pull request service sanitizes access token from error messages', function (): void {
    Http::fake([
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::response([
            'message' => 'Bad credentials for ghp_secret_token',
        ], 401),
    ]);

    expect(fn () => app(GithubPullRequestService::class)->createPullRequest(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'ghp_secret_token',
        files: [
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ],
        branchName: 'curlydots/demo',
        title: 'Update translations',
        body: 'Automated export',
    ))->toThrow(RuntimeException::class, 'GitHub pull request failed (401): Bad credentials for [REDACTED]');

    Sleep::assertNeverSlept();
});

test('github pull request service honors mock mode without sending outbound requests', function (): void {
    config()->set('external_services.mode', ExternalServiceMode::Mock->value);
    Http::fake();

    $result = app(GithubPullRequestService::class)->createPullRequest(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'ghp_secret_token',
        files: [
            ['filename' => 'translations/en.json', 'content' => '{"hello":"Hello"}'],
        ],
        branchName: 'curlydots/demo/20261231',
        title: 'Update translations',
        body: 'Automated export',
    );

    expect($result)->toBe([
        'status' => 'created',
        'pr_url' => 'https://github.com/octo/example/pull/1',
        'branch' => 'curlydots/demo/20261231',
        'changed_files_count' => 1,
    ]);

    Http::assertNothingSent();
});

test('github pull request service retries 5xx server errors with backoff and succeeds', function (): void {
    Http::fake([
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::sequence()
            ->push(['message' => 'Service Unavailable'], 503)
            ->push(['object' => ['sha' => 'base-commit-sha']], 200),
        'https://api.github.com/repos/octo/example/git/commits/base-commit-sha' => Http::response([
            'tree' => ['sha' => 'same-tree-sha'],
        ], 200),
        'https://api.github.com/repos/octo/example/git/trees' => Http::response([
            'sha' => 'same-tree-sha',
        ], 201),
    ]);

    $result = app(GithubPullRequestService::class)->createPullRequest(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'ghp_secret_token',
        files: [
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ],
        branchName: 'curlydots/demo',
        title: 'Update translations',
        body: 'Automated export',
    );

    expect($result['status'])->toBe('noop');
    Sleep::assertSleptTimes(1);
});

test('github pull request service fails cleanly after exhausting 5xx retries', function (): void {
    Http::fake([
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::response([
            'message' => 'Internal Server Error',
        ], 500),
    ]);

    expect(fn () => app(GithubPullRequestService::class)->createPullRequest(
        repository: 'octo/example',
        baseBranch: 'main',
        accessToken: 'ghp_secret_token',
        files: [
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ],
        branchName: 'curlydots/demo',
        title: 'Update translations',
        body: 'Automated export',
    ))->toThrow(RuntimeException::class, 'GitHub pull request failed (500): Internal Server Error');

    Sleep::assertSleptTimes(2);
});
