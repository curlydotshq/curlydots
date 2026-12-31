<?php

namespace App\Modules\AiCredentials\Services;

use App\Models\Team;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Exceptions\KeyDecryptionFailedException;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Services\PlatformAiCredentialResolver;
use Illuminate\Support\Str;

/**
 * A team that stored its own key runs on that key and its provider. There is no
 * fallback: when the team's key was rejected, cannot be decrypted, or the team's
 * plan no longer includes using it, the team's requests fail instead of quietly
 * running on the platform's key.
 */
class TeamAiCredentialResolver implements AiCredentialResolver
{
    public function __construct(
        private readonly PlatformAiCredentialResolver $platform,
        private readonly TeamAiKeyVault $vault,
        private readonly TeamKeyEntitlement $entitlement,
        private readonly KeyDeployment $deployment,
    ) {}

    /**
     * New work is where the team's plan is checked, and submitting a batch counts as
     * new work (AiTranslationBatchService asks here first). A batch the provider
     * already accepted is polled through forSource and left to finish.
     */
    public function forTeam(int $teamId): AiProviderCredentials
    {
        $stored = $this->keyForNewWork($teamId);

        return $stored === null ? $this->platform->forTeam($teamId) : $this->credentials($stored);
    }

    /**
     * Whose key new work would run on, without opening the key, so a web process
     * that may not decrypt keys can ask too.
     *
     * @throws AiCredentialsUnavailableException when the team's own key may not be used
     */
    public function sourceForTeam(int $teamId): AiCredentialSource
    {
        return $this->keyForNewWork($teamId) === null ? AiCredentialSource::Platform : AiCredentialSource::Team;
    }

    /**
     * Work that started on a team key continues only on that very key. A key that
     * was replaced, even by one for the same provider, may belong to another
     * account, so the work stops instead of being continued with it.
     */
    public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials
    {
        if ($source === AiCredentialSource::Platform) {
            return $this->platform->forSource($teamId, $source, $provider);
        }

        $stored = $teamId === null ? null : $this->storedKey($teamId);

        if ($stored === null || $stored->provider->value !== $provider) {
            throw new AiCredentialsUnavailableException("Team [{$teamId}] no longer has a key for AI provider [{$provider}].", 'key_removed');
        }

        if ($version === null || ! hash_equals($stored->version, $version)) {
            throw new AiCredentialsUnavailableException("Team [{$teamId}] replaced the key this work started with.", 'key_replaced');
        }

        $this->ensureNotRejected($stored);

        return $this->credentials($stored);
    }

    public function reportRejected(AiProviderCredentials $credentials): void
    {
        if ($credentials->source !== AiCredentialSource::Team || $credentials->teamId === null || $credentials->version === null) {
            return;
        }

        $stored = $this->storedKey($credentials->teamId);

        // The team may have replaced the key since the rejected request was sent.
        if ($stored === null || ! $stored->isUsable() || ! hash_equals($stored->version, $credentials->version)) {
            return;
        }

        $this->vault->markRejected($stored);
    }

    private function storedKey(int $teamId): ?TeamAiProviderKey
    {
        return TeamAiProviderKey::query()->where('team_id', $teamId)->first();
    }

    private function keyForNewWork(int $teamId): ?TeamAiProviderKey
    {
        $stored = $this->storedKey($teamId);

        if ($stored === null) {
            return null;
        }

        $team = Team::query()->find($teamId);

        if ($team === null || ! $this->entitlement->allows($team)) {
            throw new AiCredentialsUnavailableException(
                "Team [{$teamId}] stored its own AI provider key, but its plan does not include using it.",
                'plan_required',
            );
        }

        $this->ensureNotRejected($stored);

        return $stored;
    }

    private function ensureNotRejected(TeamAiProviderKey $stored): void
    {
        if (! $stored->isUsable()) {
            throw new AiCredentialsUnavailableException(
                "The {$stored->provider->label()} key of team [{$stored->team_id}] was rejected by the provider and must be replaced.",
                'key_rejected',
            );
        }
    }

    private function credentials(TeamAiProviderKey $stored): AiProviderCredentials
    {
        $remote = $stored->encrypted_key === null;
        if ($remote !== (bool) config('ai_credentials.vault.enabled')
            || ($remote && (config('ai_credentials.process_role') !== 'worker' || ! Str::isUlid($stored->version) || ! $this->deployment->canUseKeys()))) {
            throw new AiCredentialsUnavailableException('The stored AI credential cannot be used in this deployment.', 'key_undecryptable');
        }

        try {
            $key = $remote ? null : $this->vault->reveal($stored);
        } catch (KeyVaultUnavailableException|KeyDecryptionFailedException $exception) {
            throw new AiCredentialsUnavailableException(
                "The key of team [{$stored->team_id}] cannot be used: {$exception->getMessage()}",
                'key_undecryptable',
                $exception,
            );
        }

        $this->vault->markUsed($stored);

        return new AiProviderCredentials(
            provider: $stored->provider->value,
            source: AiCredentialSource::Team,
            apiKey: $key?->reveal(),
            teamId: $stored->team_id,
            version: $stored->version,
            model: $stored->model,
        );
    }
}
