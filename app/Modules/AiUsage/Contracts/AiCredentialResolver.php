<?php

namespace App\Modules\AiUsage\Contracts;

use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;

/**
 * The one place that decides which provider and key a team's AI requests use.
 * Callers store only the team ID, provider and credential source, and ask again
 * right before every provider call, so a key never lands in a job, row or cache.
 */
interface AiCredentialResolver
{
    /**
     * Provider and key for new work: the team's own key and its provider when it
     * has one, otherwise the platform's key for ai_translation.provider.
     */
    public function forTeam(int $teamId): AiProviderCredentials;

    /**
     * The key that work already started with (such as a submitted batch) must keep
     * using. $teamId is null for platform-key work that spans teams. $version is the
     * version of the credentials the work started with (AiProviderCredentials::$version).
     *
     * @throws AiCredentialsUnavailableException when that key no longer exists: a team
     *                                           key that was removed, or replaced by
     *                                           another key, even one for the same
     *                                           provider. Work never continues on a
     *                                           key it did not start with.
     */
    public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials;

    /**
     * Called when the provider answers 401 or 403 for these credentials. Only the
     * stored key these credentials came from may be marked rejected, never a key
     * that replaced it.
     */
    public function reportRejected(AiProviderCredentials $credentials): void;
}
