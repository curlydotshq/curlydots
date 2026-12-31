<?php

namespace App\Console\Commands;

use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\TeamKeyCipher;
use Illuminate\Console\Command;
use Throwable;

class VerifyStoredAiCredentialsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ai-credentials:verify-stored';

    /**
     * @var string
     */
    protected $description = 'Decrypt every stored team AI provider key with the key material of this process and report how many open. Prints no key. Run it on a worker after a rotation, before retiring old key material, and against a restored backup';

    public function handle(TeamKeyCipher $cipher, KeyDeployment $deployment): int
    {
        if (! $deployment->canVerifyStoredKeys()) {
            $this->error('This process may not open stored team AI provider keys, so nothing was verified. Run this on a worker that holds the sealing key pair.');

            return self::FAILURE;
        }

        $opened = 0;
        $outdated = 0;
        $failed = 0;

        TeamAiProviderKey::query()->orderBy('id')->each(function (TeamAiProviderKey $key) use ($cipher, &$opened, &$outdated, &$failed): void {
            try {
                $cipher->decrypt($key->encrypted_key, $key->encryptionContext());
                $opened++;
                $outdated += $cipher->isCurrent($key->encrypted_key) ? 0 : 1;
            } catch (Throwable $exception) {
                $failed++;
                $this->error("Team {$key->team_id}: {$exception->getMessage()}");
            }
        });

        $this->info("{$opened} stored key(s) open with the key material of this process.");

        if ($outdated > 0) {
            $this->warn("{$outdated} of them still use a former master key or sealing key. Run ai-credentials:reencrypt before retiring it.");
        }

        if ($failed > 0) {
            $this->error("{$failed} stored key(s) do not open. Do not retire any key material.");

            return self::FAILURE;
        }

        return $outdated > 0 ? self::INVALID : self::SUCCESS;
    }
}
