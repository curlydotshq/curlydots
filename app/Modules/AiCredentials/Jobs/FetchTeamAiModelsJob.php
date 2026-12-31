<?php

namespace App\Modules\AiCredentials\Jobs;

use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\ProviderModelClient;
use App\Modules\AiCredentials\Services\TeamAiModelList;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs where team keys may be opened and leaves the provider's models in the cache.
 */
class FetchTeamAiModelsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        private readonly int $teamId,
        private readonly string $keyVersion,
    ) {
        $this->onQueue(KeyDeployment::workerQueue());
    }

    public function handle(AiCredentialResolver $resolver, ProviderModelClient $client, TeamAiModelList $list): void
    {
        try {
            $credentials = $resolver->forTeam($this->teamId);
        } catch (AiCredentialsUnavailableException $exception) {
            report($exception);
            $list->failed($this->keyVersion);

            return;
        }

        // The key was removed or replaced since the list was asked for.
        if ($credentials->version !== $this->keyVersion) {
            $list->failed($this->keyVersion);

            return;
        }

        try {
            $list->ready($this->keyVersion, $client->list($credentials));
        } catch (AiProviderRequestException $exception) {
            if ($exception->errorCode === 'http_401') {
                $resolver->reportRejected($credentials);
            }

            report($exception);
            $list->failed($this->keyVersion);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(TeamAiModelList::class)->failed($this->keyVersion);
    }
}
