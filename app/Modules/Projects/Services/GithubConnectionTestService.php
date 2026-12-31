<?php

namespace App\Modules\Projects\Services;

use App\Enums\ExternalServiceMode;
use App\Modules\Projects\Data\GithubConnectionCheckData;
use App\Modules\Projects\Data\GithubConnectionTestResponseData;
use App\Modules\Translations\Services\Exports\GithubApiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Verifies a GitHub PAT, repository access, base branch existence, and read-only
 * Contents / Pull Requests permissions without mutating the target repository.
 */
class GithubConnectionTestService
{
    public function __construct(
        private GithubApiClient $githubApiClient,
    ) {}

    public function test(string $repository, string $baseBranch, string $accessToken): GithubConnectionTestResponseData
    {
        $normalizedRepository = trim($repository);
        $normalizedBaseBranch = trim($baseBranch);
        $normalizedAccessToken = trim($accessToken);

        if (ExternalServiceMode::current()->usesMocks()) {
            return $this->mockResult($normalizedRepository, $normalizedBaseBranch, $normalizedAccessToken);
        }

        return $this->liveResult($normalizedRepository, $normalizedBaseBranch, $normalizedAccessToken);
    }

    private function mockResult(string $repository, string $baseBranch, string $accessToken): GithubConnectionTestResponseData
    {
        $lowerToken = strtolower($accessToken);
        if (str_contains($lowerToken, 'invalid') || str_contains($lowerToken, 'expired')) {
            return $this->buildResponse(
                mode: ExternalServiceMode::Mock->value,
                tokenType: null,
                tokenExpiresAt: null,
                checks: [
                    new GithubConnectionCheckData('authentication', 'Authentication', 'fail', 'GitHub rejected this token (401). Check that it is valid and not expired.'),
                    new GithubConnectionCheckData('repository', 'Repository access', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('base_branch', 'Base branch & Contents', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('pull_requests', 'Pull requests permission', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('write_permissions', 'Write permissions', 'skipped', 'Skipped because authentication failed.'),
                ],
            );
        }

        if (str_ends_with(strtolower($repository), '/missing')) {
            return $this->buildResponse(
                mode: ExternalServiceMode::Mock->value,
                tokenType: 'fine_grained',
                tokenExpiresAt: null,
                checks: [
                    new GithubConnectionCheckData('authentication', 'Authentication', 'pass', 'Token authenticated with GitHub (mock mode).'),
                    new GithubConnectionCheckData('repository', 'Repository access', 'fail', sprintf("Repository '%s' was not found or this token does not have access to it.", $repository)),
                    new GithubConnectionCheckData('base_branch', 'Base branch & Contents', 'skipped', 'Skipped because repository access failed.'),
                    new GithubConnectionCheckData('pull_requests', 'Pull requests permission', 'skipped', 'Skipped because repository access failed.'),
                    new GithubConnectionCheckData('write_permissions', 'Write permissions', 'skipped', 'Skipped because repository access failed.'),
                ],
            );
        }

        if (strtolower($baseBranch) === 'missing') {
            return $this->buildResponse(
                mode: ExternalServiceMode::Mock->value,
                tokenType: 'fine_grained',
                tokenExpiresAt: null,
                checks: [
                    new GithubConnectionCheckData('authentication', 'Authentication', 'pass', 'Token authenticated with GitHub (mock mode).'),
                    new GithubConnectionCheckData('repository', 'Repository access', 'pass', sprintf("Repository '%s' is accessible (mock mode).", $repository)),
                    new GithubConnectionCheckData('base_branch', 'Base branch & Contents', 'fail', sprintf("Base branch '%s' was not found in '%s'.", $baseBranch, $repository)),
                    new GithubConnectionCheckData('pull_requests', 'Pull requests permission', 'pass', 'Pull requests read access verified (mock mode).'),
                    new GithubConnectionCheckData('write_permissions', 'Write permissions', 'warning', 'Read access verified. GitHub does not allow verifying fine-grained PAT write permissions without modifying the repository — ensure Contents (Read and write) and Pull requests (Read and write) are granted.'),
                ],
            );
        }

        return $this->buildResponse(
            mode: ExternalServiceMode::Mock->value,
            tokenType: 'fine_grained',
            tokenExpiresAt: null,
            checks: [
                new GithubConnectionCheckData('authentication', 'Authentication', 'pass', 'Token authenticated with GitHub (mock mode).'),
                new GithubConnectionCheckData('repository', 'Repository access', 'pass', sprintf("Repository '%s' is accessible (mock mode).", $repository)),
                new GithubConnectionCheckData('base_branch', 'Base branch & Contents', 'pass', sprintf("Base branch '%s' exists and Contents read access is working (mock mode).", $baseBranch)),
                new GithubConnectionCheckData('pull_requests', 'Pull requests permission', 'pass', 'Pull requests read access verified (mock mode).'),
                new GithubConnectionCheckData('write_permissions', 'Write permissions', 'warning', 'Read access verified. GitHub does not allow verifying fine-grained PAT write permissions without modifying the repository — ensure Contents (Read and write) and Pull requests (Read and write) are granted.'),
            ],
        );
    }

    private function liveResult(string $repository, string $baseBranch, string $accessToken): GithubConnectionTestResponseData
    {
        $checks = [];
        $tokenType = null;
        $tokenExpiresAt = null;
        $oauthScopes = null;

        try {
            $authResponse = $this->githubApiClient->send('GET', '/rate_limit', $accessToken);
        } catch (ConnectionException) {
            return $this->unreachableResponse($accessToken);
        }

        $authStatus = $authResponse->status();
        if ($authStatus === 401) {
            return $this->buildResponse(
                mode: ExternalServiceMode::Live->value,
                tokenType: null,
                tokenExpiresAt: null,
                checks: [
                    new GithubConnectionCheckData('authentication', 'Authentication', 'fail', $this->formatClientError('GitHub rejected this token', $authResponse, $accessToken)),
                    new GithubConnectionCheckData('repository', 'Repository access', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('base_branch', 'Base branch & Contents', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('pull_requests', 'Pull requests permission', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('write_permissions', 'Write permissions', 'skipped', 'Skipped because authentication failed.'),
                ],
            );
        }

        if ($authStatus >= 400 && $authStatus < 500) {
            return $this->buildResponse(
                mode: ExternalServiceMode::Live->value,
                tokenType: null,
                tokenExpiresAt: null,
                checks: [
                    new GithubConnectionCheckData('authentication', 'Authentication', 'fail', $this->formatClientError('GitHub authentication check failed', $authResponse, $accessToken)),
                    new GithubConnectionCheckData('repository', 'Repository access', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('base_branch', 'Base branch & Contents', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('pull_requests', 'Pull requests permission', 'skipped', 'Skipped because authentication failed.'),
                    new GithubConnectionCheckData('write_permissions', 'Write permissions', 'skipped', 'Skipped because authentication failed.'),
                ],
            );
        }

        if ($authStatus >= 500 || $authResponse->redirect()) {
            return $this->buildResponse(
                mode: ExternalServiceMode::Live->value,
                tokenType: null,
                tokenExpiresAt: null,
                checks: [
                    new GithubConnectionCheckData('authentication', 'Authentication', 'fail', sprintf('GitHub API is temporarily unavailable (HTTP %d). Try again in a moment.', $authStatus)),
                    new GithubConnectionCheckData('repository', 'Repository access', 'skipped', 'Skipped because GitHub could not be reached.'),
                    new GithubConnectionCheckData('base_branch', 'Base branch & Contents', 'skipped', 'Skipped because GitHub could not be reached.'),
                    new GithubConnectionCheckData('pull_requests', 'Pull requests permission', 'skipped', 'Skipped because GitHub could not be reached.'),
                    new GithubConnectionCheckData('write_permissions', 'Write permissions', 'skipped', 'Skipped because GitHub could not be reached.'),
                ],
            );
        }

        $scopesHeader = $authResponse->header('X-OAuth-Scopes');
        if ($authResponse->hasHeader('X-OAuth-Scopes')) {
            $tokenType = 'classic';
            $oauthScopes = array_values(array_filter(array_map('trim', explode(',', $scopesHeader)), static fn (string $scope): bool => $scope !== ''));
        } else {
            $tokenType = 'fine_grained';
        }

        $expirationHeader = trim($authResponse->header('github-authentication-token-expiration'));
        if ($expirationHeader !== '') {
            $tokenExpiresAt = $expirationHeader;
        }

        $checks[] = new GithubConnectionCheckData(
            key: 'authentication',
            label: 'Authentication',
            status: 'pass',
            message: $tokenType === 'classic'
                ? 'Classic personal access token authenticated with GitHub.'
                : 'Fine-grained personal access token authenticated with GitHub.',
        );

        try {
            $repoResponse = $this->githubApiClient->send('GET', "/repos/{$repository}", $accessToken);
        } catch (ConnectionException) {
            return $this->unreachableResponse($accessToken, $checks, $tokenType, $tokenExpiresAt);
        }

        $repoStatus = $repoResponse->status();
        if ($repoStatus >= 400) {
            $repoMessage = match (true) {
                $repoStatus === 404 => sprintf("Repository '%s' was not found, or this token does not have access to it.", $repository),
                $repoStatus === 403 => $this->formatForbiddenError(sprintf("Access to repository '%s' was denied", $repository), $repoResponse, $accessToken),
                $repoStatus < 500 => $this->formatClientError(sprintf("Repository '%s' check failed", $repository), $repoResponse, $accessToken),
                default => sprintf('GitHub API returned HTTP %d while checking the repository.', $repoStatus),
            };
            $checks[] = new GithubConnectionCheckData('repository', 'Repository access', 'fail', $repoMessage);
            $checks[] = new GithubConnectionCheckData('base_branch', 'Base branch & Contents', 'skipped', 'Skipped because repository access failed.');
            $checks[] = new GithubConnectionCheckData('pull_requests', 'Pull requests permission', 'skipped', 'Skipped because repository access failed.');
            $checks[] = new GithubConnectionCheckData('write_permissions', 'Write permissions', 'skipped', 'Skipped because repository access failed.');

            return $this->buildResponse(ExternalServiceMode::Live->value, $tokenType, $tokenExpiresAt, $checks);
        }

        $repoPayload = $repoResponse->json();
        $isPrivate = is_array($repoPayload) && ($repoPayload['private'] ?? false) === true;
        $userHasPushPermission = is_array($repoPayload) && is_array($repoPayload['permissions'] ?? null)
            ? (bool) ($repoPayload['permissions']['push'] ?? false)
            : null;

        $checks[] = new GithubConnectionCheckData(
            key: 'repository',
            label: 'Repository access',
            status: 'pass',
            message: sprintf("Repository '%s' is accessible (%s).", $repository, $isPrivate ? 'private' : 'public'),
        );

        $encodedBaseRef = implode('/', array_map('rawurlencode', explode('/', "heads/{$baseBranch}")));
        try {
            $branchResponse = $this->githubApiClient->send('GET', "/repos/{$repository}/git/ref/{$encodedBaseRef}", $accessToken);
        } catch (ConnectionException) {
            return $this->unreachableResponse($accessToken, $checks, $tokenType, $tokenExpiresAt);
        }

        $branchStatus = $branchResponse->status();
        if ($branchStatus >= 200 && $branchStatus < 300) {
            $checks[] = new GithubConnectionCheckData(
                key: 'base_branch',
                label: 'Base branch & Contents',
                status: 'pass',
                message: sprintf("Base branch '%s' exists and Contents read access is working.", $baseBranch),
            );
        } elseif ($branchStatus === 404) {
            $checks[] = new GithubConnectionCheckData(
                key: 'base_branch',
                label: 'Base branch & Contents',
                status: 'fail',
                message: sprintf("Base branch '%s' was not found in '%s'.", $baseBranch, $repository),
            );
        } elseif ($branchStatus === 403) {
            $checks[] = new GithubConnectionCheckData(
                key: 'base_branch',
                label: 'Base branch & Contents',
                status: 'fail',
                message: $this->formatForbiddenError('Token lacks Contents permission for this repository', $branchResponse, $accessToken),
            );
        } elseif ($branchStatus === 409) {
            $checks[] = new GithubConnectionCheckData(
                key: 'base_branch',
                label: 'Base branch & Contents',
                status: 'fail',
                message: sprintf("Repository '%s' appears to be empty (no commits on '%s').", $repository, $baseBranch),
            );
        } elseif ($branchStatus >= 400 && $branchStatus < 500) {
            $checks[] = new GithubConnectionCheckData(
                key: 'base_branch',
                label: 'Base branch & Contents',
                status: 'fail',
                message: $this->formatClientError('Base branch check failed', $branchResponse, $accessToken),
            );
        } else {
            $checks[] = new GithubConnectionCheckData(
                key: 'base_branch',
                label: 'Base branch & Contents',
                status: 'fail',
                message: sprintf('GitHub API returned HTTP %d while checking the base branch.', $branchStatus),
            );
        }

        try {
            $pullsResponse = $this->githubApiClient->send('GET', "/repos/{$repository}/pulls?state=open&per_page=1", $accessToken);
        } catch (ConnectionException) {
            return $this->unreachableResponse($accessToken, $checks, $tokenType, $tokenExpiresAt);
        }

        $pullsStatus = $pullsResponse->status();
        if ($pullsStatus >= 200 && $pullsStatus < 300) {
            $checks[] = new GithubConnectionCheckData(
                key: 'pull_requests',
                label: 'Pull requests permission',
                status: 'pass',
                message: $isPrivate
                    ? 'Pull requests read access verified.'
                    : 'Pull requests endpoint is reachable (public repository; token PR scope is enforced when opening a PR).',
            );
        } elseif ($pullsStatus === 403) {
            $checks[] = new GithubConnectionCheckData(
                key: 'pull_requests',
                label: 'Pull requests permission',
                status: 'fail',
                message: $this->formatForbiddenError('Token lacks Pull requests permission for this repository', $pullsResponse, $accessToken),
            );
        } elseif ($pullsStatus >= 400 && $pullsStatus < 500) {
            $checks[] = new GithubConnectionCheckData(
                key: 'pull_requests',
                label: 'Pull requests permission',
                status: 'fail',
                message: $this->formatClientError('Pull requests permission check failed', $pullsResponse, $accessToken),
            );
        } else {
            $checks[] = new GithubConnectionCheckData(
                key: 'pull_requests',
                label: 'Pull requests permission',
                status: 'fail',
                message: sprintf('GitHub API returned HTTP %d while checking pull requests access.', $pullsStatus),
            );
        }

        $checks[] = $this->evaluateWritePermissions($tokenType, $oauthScopes, $isPrivate, $userHasPushPermission);

        return $this->buildResponse(ExternalServiceMode::Live->value, $tokenType, $tokenExpiresAt, $checks);
    }

    /**
     * @param  list<string>|null  $oauthScopes
     */
    private function evaluateWritePermissions(
        string $tokenType,
        ?array $oauthScopes,
        bool $isPrivate,
        ?bool $userHasPushPermission,
    ): GithubConnectionCheckData {
        if ($userHasPushPermission === false) {
            return new GithubConnectionCheckData(
                key: 'write_permissions',
                label: 'Write permissions',
                status: 'fail',
                message: 'The GitHub account for this token does not have push access to this repository.',
            );
        }

        if ($tokenType === 'classic') {
            $scopes = $oauthScopes ?? [];
            $hasRepoScope = in_array('repo', $scopes, true);
            $hasPublicRepoScope = in_array('public_repo', $scopes, true);

            if ($hasRepoScope || (! $isPrivate && $hasPublicRepoScope)) {
                return new GithubConnectionCheckData(
                    key: 'write_permissions',
                    label: 'Write permissions',
                    status: 'pass',
                    message: sprintf("Classic PAT has required '%s' scope for creating commits, branches, and pull requests.", $hasRepoScope ? 'repo' : 'public_repo'),
                );
            }

            return new GithubConnectionCheckData(
                key: 'write_permissions',
                label: 'Write permissions',
                status: 'fail',
                message: $isPrivate
                    ? "Classic PAT is missing the 'repo' scope required for private repositories."
                    : "Classic PAT is missing the 'repo' or 'public_repo' scope required to push branches and open pull requests.",
            );
        }

        return new GithubConnectionCheckData(
            key: 'write_permissions',
            label: 'Write permissions',
            status: 'warning',
            message: 'Read access verified. GitHub does not allow verifying fine-grained PAT write permissions without modifying the repository — ensure Contents (Read and write) and Pull requests (Read and write) are granted.',
        );
    }

    /**
     * @param  list<GithubConnectionCheckData>  $checks
     */
    private function buildResponse(
        string $mode,
        ?string $tokenType,
        ?string $tokenExpiresAt,
        array $checks,
    ): GithubConnectionTestResponseData {
        $failedChecks = array_values(array_filter(
            $checks,
            static fn (GithubConnectionCheckData $check): bool => $check->status === 'fail',
        ));
        $ok = $failedChecks === [];

        $summary = $ok
            ? 'GitHub connection verified.'
            : sprintf('%d connection %s failed.', count($failedChecks), count($failedChecks) === 1 ? 'check' : 'checks');

        return new GithubConnectionTestResponseData(
            ok: $ok,
            mode: $mode,
            summary: $summary,
            token_type: $tokenType,
            token_expires_at: $tokenExpiresAt,
            checks: $checks,
        );
    }

    /**
     * @param  list<GithubConnectionCheckData>  $completedChecks
     */
    private function unreachableResponse(
        string $accessToken,
        array $completedChecks = [],
        ?string $tokenType = null,
        ?string $tokenExpiresAt = null,
    ): GithubConnectionTestResponseData {
        $allKeys = [
            'authentication' => 'Authentication',
            'repository' => 'Repository access',
            'base_branch' => 'Base branch & Contents',
            'pull_requests' => 'Pull requests permission',
            'write_permissions' => 'Write permissions',
        ];
        $existing = array_map(static fn (GithubConnectionCheckData $check): string => $check->key, $completedChecks);
        $checks = $completedChecks;
        $firstMissing = true;

        foreach ($allKeys as $key => $label) {
            if (in_array($key, $existing, true)) {
                continue;
            }

            if ($firstMissing) {
                $checks[] = new GithubConnectionCheckData(
                    key: $key,
                    label: $label,
                    status: 'fail',
                    message: $this->githubApiClient->sanitizeMessage('Could not connect to GitHub API. Try again in a moment.', $accessToken),
                );
                $firstMissing = false;
            } else {
                $checks[] = new GithubConnectionCheckData(
                    key: $key,
                    label: $label,
                    status: 'skipped',
                    message: 'Skipped because GitHub API could not be reached.',
                );
            }
        }

        return $this->buildResponse(ExternalServiceMode::Live->value, $tokenType, $tokenExpiresAt, $checks);
    }

    private function formatClientError(string $prefix, Response $response, string $accessToken): string
    {
        $detail = $this->githubApiClient->extractErrorMessage($response);
        $message = $detail !== ''
            ? sprintf('%s (%d): %s', $prefix, $response->status(), $detail)
            : sprintf('%s (%d).', $prefix, $response->status());

        return $this->githubApiClient->sanitizeMessage($message, $accessToken);
    }

    private function formatForbiddenError(string $prefix, Response $response, string $accessToken): string
    {
        if (trim($response->header('X-GitHub-SSO')) !== '') {
            return $this->githubApiClient->sanitizeMessage(
                sprintf('%s (403): Organization SAML SSO authorization is required for this token.', $prefix),
                $accessToken,
            );
        }

        if ($response->header('X-RateLimit-Remaining') === '0') {
            return $this->githubApiClient->sanitizeMessage(
                sprintf('%s (403): GitHub API rate limit exceeded. Try again later.', $prefix),
                $accessToken,
            );
        }

        return $this->formatClientError($prefix, $response, $accessToken);
    }
}
