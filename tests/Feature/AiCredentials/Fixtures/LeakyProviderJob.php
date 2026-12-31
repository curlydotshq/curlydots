<?php

namespace Tests\Feature\AiCredentials\Fixtures;

use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/**
 * The worst case for a job that uses a team's key: the provider echoes the whole key
 * in its error, the key was passed around as a plain argument, and the job fails.
 */
class LeakyProviderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $teamId) {}

    public function handle(AiCredentialResolver $credentials): void
    {
        $this->callProvider($credentials->forTeam($this->teamId)->apiKey());
    }

    private function callProvider(string $apiKey): never
    {
        throw new RuntimeException(
            'Sending to the model failed.',
            previous: new RuntimeException("HTTP request returned status code 401: Incorrect API key provided: {$apiKey}. Authorization: Bearer {$apiKey}"),
        );
    }
}
