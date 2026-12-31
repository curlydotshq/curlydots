<?php

namespace App\Modules\AiCredentials\Services;

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\TeamAiProviderKeyStatus;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Support\SecretRedactor;
use App\Modules\AiCredentials\Support\SecretString;
use Illuminate\Support\Facades\Log;

/**
 * The only way a team's key is stored, replaced, removed or read back.
 */
class TeamAiKeyVault
{
    private const LAST_USED_RESOLUTION_MINUTES = 60;

    public function __construct(
        private readonly TeamKeyCipher $cipher,
        private readonly SecretRedactor $redactor,
        private readonly KeyDeployment $deployment,
    ) {}

    /**
     * Whether teams can store keys on this installation: the feature is enabled and
     * the deployment meets every guarantee it has to.
     */
    public function isAvailable(): bool
    {
        return $this->deployment->canStoreKeys();
    }

    public function store(Team $team, ?User $user, AiKeyProvider $provider, SecretString $key): TeamAiProviderKey
    {
        if (config('ai_credentials.vault.enabled') || ! $this->deployment->canStoreKeys()) {
            throw new KeyVaultUnavailableException('This installation is not set up to store team AI provider keys.');
        }

        $this->redactor->remember($key->reveal());

        $encrypted = $this->cipher->encrypt($key, TeamAiProviderKey::encryptionContextFor($team->id, $provider));

        [$stored, $replaced] = $team->getConnection()->transaction(function () use ($team, $user, $provider, $key, $encrypted): array {
            Team::query()->lockForUpdate()->findOrFail($team->id);
            if ($team->aiProviderKey()->whereNull('encrypted_key')->exists() || $team->getConnection()->table('team_vault_operations')->where('team_id', $team->id)->whereNotNull('encrypted_request')->exists()) {
                throw new KeyVaultUnavailableException('Reconnect the vault before replacing this key.');
            }
            $previous = TeamAiProviderKey::query()->where('team_id', $team->id)->first();
            $previous?->delete();

            $stored = TeamAiProviderKey::query()->create([
                'team_id' => $team->id,
                'provider' => $provider,
                'model' => $previous?->modelFor($provider),
                'encrypted_key' => $encrypted,
                'key_hint' => $key->hint(),
                'status' => TeamAiProviderKeyStatus::Active,
                'created_by_user_id' => $user?->id,
                'verified_at' => now(),
            ]);

            return [$stored, $previous !== null];
        });

        $this->audit($replaced ? 'replaced' : 'stored', $stored, $user);

        return $stored;
    }

    public function remove(Team $team, ?User $user): bool
    {
        $stored = TeamAiProviderKey::query()->where('team_id', $team->id)->first();

        if ($stored === null) {
            return false;
        }

        if ($stored->encrypted_key === null) {
            throw new KeyVaultUnavailableException('Reconnect the vault before removing this key.');
        }
        $stored->delete();
        $this->audit('removed', $stored, $user);

        return true;
    }

    /**
     * @param  string|null  $model  null for the configured default
     */
    public function chooseModel(TeamAiProviderKey $stored, ?string $model, ?User $user): void
    {
        $stored->update(['model' => $model]);
        $this->audit('model changed', $stored, $user);
    }

    /**
     * Decrypts a team's key for one provider request. Call it right before sending
     * and let the result go out of scope afterwards.
     */
    public function reveal(TeamAiProviderKey $stored): SecretString
    {
        if ($stored->encrypted_key === null || config('ai_credentials.vault.enabled') || ! $this->deployment->canUseKeys()) {
            throw new KeyVaultUnavailableException('This process is not allowed to decrypt team AI provider keys.');
        }

        $key = $this->cipher->decrypt($stored->encrypted_key, $stored->encryptionContext());
        $this->redactor->remember($key->reveal());

        return $key;
    }

    public function markUsed(TeamAiProviderKey $stored): void
    {
        if ($stored->last_used_at?->gt(now()->subMinutes(self::LAST_USED_RESOLUTION_MINUTES))) {
            return;
        }

        $stored->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    public function markRejected(TeamAiProviderKey $stored): void
    {
        if (! $stored->isUsable()) {
            return;
        }

        $stored->forceFill([
            'status' => TeamAiProviderKeyStatus::Rejected,
            'rejected_at' => now(),
        ])->save();

        $this->audit('rejected', $stored, null);
    }

    private function audit(string $action, TeamAiProviderKey $stored, ?User $user): void
    {
        Log::info('Team AI provider key '.$action.'.', [
            'team_id' => $stored->team_id,
            'provider' => $stored->provider->value,
            'model' => $stored->model,
            'key_version' => $stored->version,
            'key_hint' => $stored->key_hint,
            'user_id' => $user?->id,
        ]);
    }
}
