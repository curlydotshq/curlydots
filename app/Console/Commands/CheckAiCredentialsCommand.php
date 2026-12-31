<?php

namespace App\Console\Commands;

use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\ProviderTransport;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class CheckAiCredentialsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ai-credentials:check {--skip-handshake : Offline diagnosis only: do not contact the providers. Never reports a deployment as ready}';

    /**
     * @var string
     */
    protected $description = 'Check that this process may hold team AI provider keys: every deployment guarantee, and a TLS handshake with each provider the way a team key would travel (sends no key). Fails when anything is missing; run it in each web and worker deployment before it takes traffic';

    public function handle(KeyDeployment $deployment, ProviderTransport $transport): int
    {
        $failed = false;

        $this->line('Process role: '.$deployment->role());
        $this->line('Deployment guarantees required: '.($deployment->requiresGuarantees() ? 'yes' : 'no (not production, and switched off)'));
        $this->line('Hybrid post-quantum TLS to providers: '.($transport->requiresPostQuantum() ? 'required' : 'not required (verified HTTPS only)'));

        foreach ($deployment->checks() as $check) {
            $failed = $failed || ! $check['ok'];
            $line = "{$check['name']}: {$check['detail']}";
            $check['ok'] ? $this->info('[ok]   '.$line) : $this->error('[fail] '.$line);
        }

        $skipHandshakes = (bool) $this->option('skip-handshake');

        if (config('ai_credentials.vault.enabled')) {
            $this->line('The private vault handles provider connections. This check verifies local configuration only.');

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        if (! $skipHandshakes) {
            $failed = ! $this->handshakes($transport) || $failed;
        }

        if ($failed) {
            $this->error('Team AI provider keys stay switched off in this process.');

            return self::FAILURE;
        }

        if ($skipHandshakes && $deployment->requiresGuarantees()) {
            $this->warn('The provider handshakes were skipped, so this run does not show that the deployment is ready. Run it again without --skip-handshake.');

            return self::INVALID;
        }

        $this->info($deployment->canUseKeys() ? 'This process may store and use team AI provider keys.' : 'This process may store team AI provider keys. It cannot decrypt them.');

        return self::SUCCESS;
    }

    /**
     * Connects to each provider with exactly the client options a team's key is
     * sent with, and without a key.
     */
    private function handshakes(ProviderTransport $transport): bool
    {
        $succeeded = true;
        $how = $transport->requiresPostQuantum()
            ? 'TLS 1.3 with '.ProviderTransport::POST_QUANTUM_GROUP
            : 'verified HTTPS';

        foreach (AiKeyProvider::cases() as $provider) {
            try {
                $status = Http::withOptions($transport->clientOptions())->timeout(15)->connectTimeout(5)->get($provider->verificationUrl())->status();
                $this->info("[ok]   {$provider->host()}: {$how} negotiated (HTTP {$status} without a key, as expected).");
            } catch (ConnectionException $exception) {
                $succeeded = false;
                $this->error("[fail] {$provider->host()}: no connection over {$how}. {$exception->getMessage()}");
            }
        }

        return $succeeded;
    }
}
