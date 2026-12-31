<?php

namespace App\Modules\AiUsage\Data;

use App\Modules\AiCredentials\Services\PrivateVaultClient;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use Illuminate\Support\Str;
use JsonSerializable;
use LogicException;
use SensitiveParameter;
use Stringable;
use WeakMap;

/**
 * The provider and key a request is sent with. Resolve it right before sending and
 * never store it: it refuses to be serialized, so it cannot end up in a queue
 * payload. The key lives outside the object, so no rendering of it (var_export,
 * array casts, VarDumper, reflection) can print the key.
 *
 * version names the stored key these credentials came from without revealing
 * anything about it; it is null for the platform's key. Work that outlives one
 * request (a batch) stores it and asks for the same version again.
 *
 * model is the one the team chose for its own key; null means the configured default.
 */
final class AiProviderCredentials implements JsonSerializable, Stringable
{
    /**
     * Settings for a team's own key. They replace the platform's settings, so the
     * platform's organization, project, beta headers and URL overrides are never
     * sent with a team's key.
     *
     * @var array<string, array<string, mixed>>
     */
    private const TEAM_PROVIDER_CONFIG = [
        'openai' => ['url' => 'https://api.openai.com/v1', 'organization' => null, 'project' => null],
        'anthropic' => ['url' => 'https://api.anthropic.com/v1', 'version' => '2023-06-01', 'anthropic_beta' => null],
        'gemini' => ['url' => 'https://generativelanguage.googleapis.com/v1beta/models'],
    ];

    /** @var WeakMap<self, string>|null */
    private static ?WeakMap $apiKeys = null;

    public readonly bool $usesVault;

    public function __construct(
        public readonly string $provider,
        public readonly AiCredentialSource $source,
        #[SensitiveParameter] ?string $apiKey,
        public readonly ?int $teamId = null,
        public readonly ?string $version = null,
        public readonly ?string $model = null,
    ) {
        if ($source === AiCredentialSource::Team && ! isset(self::TEAM_PROVIDER_CONFIG[$provider])) {
            throw new LogicException("Team keys are not supported for AI provider [{$provider}].");
        }

        $this->usesVault = $apiKey === null;
        if ($apiKey === null) {
            if ($source !== AiCredentialSource::Team || $teamId === null || $teamId < 1 || ! Str::isUlid($version)) {
                throw new LogicException('Invalid private vault reference.');
            }

            return;
        }

        self::$apiKeys ??= new WeakMap;
        self::$apiKeys[$this] = $apiKey;
    }

    public function apiKey(): string
    {
        return self::$apiKeys[$this] ?? throw new LogicException('AI provider credentials lost their key.');
    }

    public function withModel(?string $model): self
    {
        return new self(
            provider: $this->provider,
            source: $this->source,
            apiKey: $this->usesVault ? null : $this->apiKey(),
            teamId: $this->teamId,
            version: $this->version,
            model: $model,
        );
    }

    public function __clone(): void
    {
        throw new LogicException('AI provider credentials must not be cloned.');
    }

    /**
     * The complete Prism provider config for this key. Pass it to Prism's using() and
     * read URLs and headers from it, never from config('prism.providers.*') directly.
     *
     * @return array<string, mixed>
     */
    public function providerConfig(): array
    {
        $base = $this->source === AiCredentialSource::Team
            ? self::TEAM_PROVIDER_CONFIG[$this->provider]
            : (array) config('prism.providers.'.$this->provider, []);

        if ($this->usesVault) {
            $base['url'] = app(PrivateVaultClient::class)->url().parse_url($base['url'], PHP_URL_PATH);

            return [...$base, 'api_key' => ''];
        }

        return [...$base, 'api_key' => $this->apiKey()];
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->redacted();
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->redacted();
    }

    public function __toString(): string
    {
        return sprintf('%s credentials for %s (key redacted)', $this->source->value, $this->provider);
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('AI provider credentials must not be serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('AI provider credentials must not be unserialized.');
    }

    /**
     * @return array<string, mixed>
     */
    private function redacted(): array
    {
        return ['provider' => $this->provider, 'source' => $this->source->value, 'team_id' => $this->teamId, 'api_key' => '[redacted]'];
    }
}
