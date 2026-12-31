<?php

namespace App\Modules\Translations\Services\Exports;

use App\Enums\ExternalServiceMode;
use App\Modules\Translations\Enums\GithubPullRequestStatus;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

class GithubPullRequestService
{
    public function __construct(
        private GithubApiClient $githubApiClient,
    ) {}

    /**
     * @param  list<array{filename: string, content: string}>  $files
     * @return array{status: 'created'|'noop', pr_url: ?string, branch: string, changed_files_count: int}
     */
    public function createPullRequest(
        string $repository,
        string $baseBranch,
        string $accessToken,
        array $files,
        string $branchName,
        string $title,
        string $body,
    ): array {
        $normalizedRepository = trim($repository);
        if (preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $normalizedRepository) !== 1) {
            throw new RuntimeException('GitHub repository must use owner/repo format.');
        }

        $normalizedBaseBranch = trim($baseBranch);
        if ($normalizedBaseBranch === '') {
            throw new RuntimeException('GitHub base branch must not be empty.');
        }

        $normalizedAccessToken = trim($accessToken);
        if ($normalizedAccessToken === '') {
            throw new RuntimeException('GitHub access token must not be empty.');
        }

        $normalizedBranchName = trim($branchName);
        if ($normalizedBranchName === '') {
            throw new RuntimeException('GitHub pull request branch name must not be empty.');
        }

        if ($files === []) {
            throw new RuntimeException('Pull request files must not be empty.');
        }

        $treeEntries = [];
        $seenFilenames = [];
        foreach ($files as $file) {
            $filename = $this->normalizeRepositoryFilename($file['filename']);
            if (isset($seenFilenames[$filename])) {
                throw new RuntimeException(sprintf('Duplicate pull request filename: %s', $filename));
            }
            $seenFilenames[$filename] = true;

            $treeEntries[] = [
                'path' => $filename,
                'mode' => '100644',
                'type' => 'blob',
                'content' => $file['content'],
            ];
        }

        if (ExternalServiceMode::current()->usesMocks()) {
            return [
                'status' => GithubPullRequestStatus::Created->value,
                'pr_url' => sprintf('https://github.com/%s/pull/1', $normalizedRepository),
                'branch' => $normalizedBranchName,
                'changed_files_count' => count($treeEntries),
            ];
        }

        $encodedBaseRef = implode('/', array_map('rawurlencode', explode('/', "heads/{$normalizedBaseBranch}")));
        $baseRefResponse = $this->requestJson(
            method: 'GET',
            endpoint: "/repos/{$normalizedRepository}/git/ref/{$encodedBaseRef}",
            accessToken: $normalizedAccessToken,
        );
        $baseCommitSha = $this->nestedStringOrThrow(
            $baseRefResponse,
            'object',
            'sha',
            'Missing base commit sha for base branch.',
        );

        $baseCommitResponse = $this->requestJson(
            method: 'GET',
            endpoint: "/repos/{$normalizedRepository}/git/commits/{$baseCommitSha}",
            accessToken: $normalizedAccessToken,
        );
        $baseTreeSha = $this->nestedStringOrThrow(
            $baseCommitResponse,
            'tree',
            'sha',
            'Missing base tree sha.',
        );

        $treeResponse = $this->requestJson(
            method: 'POST',
            endpoint: "/repos/{$normalizedRepository}/git/trees",
            accessToken: $normalizedAccessToken,
            payload: [
                'base_tree' => $baseTreeSha,
                'tree' => $treeEntries,
            ],
        );
        $createdTreeSha = $this->stringOrThrow($treeResponse, 'sha', 'Missing tree sha in tree creation response.');

        if ($createdTreeSha === $baseTreeSha) {
            return [
                'status' => GithubPullRequestStatus::Noop->value,
                'pr_url' => null,
                'branch' => $normalizedBaseBranch,
                'changed_files_count' => 0,
            ];
        }

        $commitResponse = $this->requestJson(
            method: 'POST',
            endpoint: "/repos/{$normalizedRepository}/git/commits",
            accessToken: $normalizedAccessToken,
            payload: [
                'message' => 'chore(translations): update exported translations',
                'tree' => $createdTreeSha,
                'parents' => [$baseCommitSha],
            ],
        );
        $createdCommitSha = $this->stringOrThrow($commitResponse, 'sha', 'Missing commit sha in commit creation response.');

        $createdBranch = $this->createUniqueBranch(
            repository: $normalizedRepository,
            requestedBranchName: $normalizedBranchName,
            commitSha: $createdCommitSha,
            accessToken: $normalizedAccessToken,
        );

        $pullResponse = $this->requestJson(
            method: 'POST',
            endpoint: "/repos/{$normalizedRepository}/pulls",
            accessToken: $normalizedAccessToken,
            payload: [
                'title' => $title,
                'body' => $body,
                'head' => $createdBranch,
                'base' => $normalizedBaseBranch,
            ],
        );
        $prUrl = $this->stringOrThrow($pullResponse, 'html_url', 'Missing pull request URL in response.');

        return [
            'status' => GithubPullRequestStatus::Created->value,
            'pr_url' => $prUrl,
            'branch' => $createdBranch,
            'changed_files_count' => count($treeEntries),
        ];
    }

    private function createUniqueBranch(
        string $repository,
        string $requestedBranchName,
        string $commitSha,
        string $accessToken,
    ): string {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidateBranch = $attempt === 0
                ? $requestedBranchName
                : sprintf('%s-%d', $requestedBranchName, $attempt + 1);

            try {
                $this->requestJson(
                    method: 'POST',
                    endpoint: "/repos/{$repository}/git/refs",
                    accessToken: $accessToken,
                    payload: [
                        'ref' => "refs/heads/{$candidateBranch}",
                        'sha' => $commitSha,
                    ],
                );

                return $candidateBranch;
            } catch (RuntimeException $exception) {
                if (
                    str_contains($exception->getMessage(), 'Reference already exists')
                    || str_contains($exception->getMessage(), 'already exists')
                ) {
                    continue;
                }

                throw $exception;
            }
        }

        throw new RuntimeException('Could not create a unique branch name after multiple attempts.');
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function requestJson(
        string $method,
        string $endpoint,
        string $accessToken,
        ?array $payload = null,
    ): array {
        try {
            $response = $this->githubApiClient->send($method, $endpoint, $accessToken, $payload);
        } catch (ConnectionException $exception) {
            throw new RuntimeException(
                $this->githubApiClient->sanitizeMessage('GitHub API request failed: could not connect to GitHub.', $accessToken),
                0,
                $exception,
            );
        }

        $status = $response->status();
        if ($status >= 400 && $status < 500) {
            $message = $this->githubApiClient->extractErrorMessage($response);
            $errorText = match ($status) {
                401 => $message !== ''
                    ? sprintf('GitHub pull request failed (401): %s. Check that the GitHub access token is valid and not expired.', $message)
                    : 'GitHub pull request failed (401): authentication failed. Check that the GitHub access token is valid and not expired.',
                403 => $message !== ''
                    ? sprintf('GitHub pull request failed (403): %s', $message)
                    : 'GitHub pull request failed (403): insufficient GitHub token permissions.',
                404 => $message !== ''
                    ? sprintf('GitHub pull request failed (404): %s', $message)
                    : 'GitHub pull request failed (404): repository or base branch was not found.',
                409 => $message !== ''
                    ? sprintf('GitHub pull request failed (409): %s', $message)
                    : 'GitHub pull request failed (409): repository conflict.',
                422 => $message !== ''
                    ? sprintf('GitHub pull request failed (422): %s', $message)
                    : 'GitHub pull request failed (422): GitHub rejected the request.',
                default => $message !== ''
                    ? sprintf('GitHub pull request failed (%d): %s', $status, $message)
                    : sprintf('GitHub pull request request failed with status %d.', $status),
            };

            throw new RuntimeException($this->githubApiClient->sanitizeMessage($errorText, $accessToken));
        }

        if ($status >= 500) {
            $message = $this->githubApiClient->extractErrorMessage($response);
            $errorText = $message !== ''
                ? sprintf('GitHub pull request failed (%d): %s', $status, $message)
                : sprintf('GitHub API returned server error %d.', $status);

            throw new RuntimeException($this->githubApiClient->sanitizeMessage($errorText, $accessToken));
        }

        if ($response->redirect()) {
            throw new RuntimeException(sprintf('GitHub API unexpectedly redirected with status %d.', $status));
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new RuntimeException('GitHub API returned an invalid response payload.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function normalizeRepositoryFilename(string $filename): string
    {
        if (str_contains($filename, "\0")) {
            throw new RuntimeException('Pull request filename contains invalid null byte.');
        }

        $normalized = str_replace('\\', '/', trim($filename));
        if ($normalized === '' || str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:\//', $normalized) === 1) {
            throw new RuntimeException(sprintf('Pull request filename must be a relative path: %s', $filename));
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException(sprintf('Pull request filename contains an invalid path segment: %s', $filename));
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function stringOrThrow(array $payload, string $key, string $errorMessage): string
    {
        $value = $payload[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException($errorMessage);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function nestedStringOrThrow(array $payload, string $outerKey, string $innerKey, string $errorMessage): string
    {
        $outer = $payload[$outerKey] ?? null;
        if (! is_array($outer)) {
            throw new RuntimeException($errorMessage);
        }

        $value = $outer[$innerKey] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException($errorMessage);
        }

        return $value;
    }
}
