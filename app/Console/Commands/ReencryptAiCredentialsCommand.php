<?php

namespace App\Console\Commands;

use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\TeamKeyCipher;
use Illuminate\Console\Command;
use Throwable;

class ReencryptAiCredentialsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ai-credentials:reencrypt';

    /**
     * @var string
     */
    protected $description = 'Bring stored team AI provider keys to the current master key and sealing key (run on a worker after rotating either, then run ai-credentials:verify-stored)';

    public function handle(TeamKeyCipher $cipher, KeyDeployment $deployment): int
    {
        if (! $deployment->canMaintainKeys()) {
            $this->error('This process may not open stored team AI provider keys, so nothing was changed. Run this on a worker that passes ai-credentials:check.');

            return self::FAILURE;
        }

        $updated = 0;
        $failed = 0;

        TeamAiProviderKey::query()->orderBy('id')->each(function (TeamAiProviderKey $key) use ($cipher, &$updated, &$failed): void {
            if ($cipher->isCurrent($key->encrypted_key)) {
                return;
            }

            try {
                $key->forceFill([
                    'encrypted_key' => $cipher->reencrypt($key->encrypted_key, $key->encryptionContext()),
                ])->saveQuietly();
                $updated++;
            } catch (Throwable $exception) {
                $failed++;
                $this->error("Team {$key->team_id}: {$exception->getMessage()}");
            }
        });

        $this->info("Re-encrypted {$updated} stored key(s).");

        if ($failed > 0) {
            $this->error("{$failed} stored key(s) could not be re-encrypted. Keep the previous master key and sealing private key configured, and run this on a worker.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
