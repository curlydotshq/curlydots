<?php

namespace App\Modules\AiCredentials\Services;

use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Exceptions\UntrustedProviderHostException;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\RequestInterface;

/**
 * How a team's key travels to its provider: HTTPS with verified certificates, no
 * redirects, and only to the provider's own host. Where the operator requires it,
 * also TLS 1.3 with hybrid post-quantum key exchange, without which the request
 * fails. Requests on the platform's key keep the operator's TLS settings and host,
 * and never follow redirects either.
 */
class ProviderTransport
{
    /** Hybrid key exchange: X25519 combined with ML-KEM-768 (FIPS 203). */
    public const POST_QUANTUM_GROUP = 'X25519MLKEM768';

    private const MINIMUM_OPENSSL_VERSION = '3.5.0';

    private const NO_REDIRECTS = ['allow_redirects' => false];

    /**
     * For Prism: pass the result to withClientOptions().
     *
     * @return array<string, mixed>
     */
    public function clientOptionsFor(AiProviderCredentials $credentials): array
    {
        if ($credentials->source !== AiCredentialSource::Team) {
            return self::NO_REDIRECTS;
        }

        if ($credentials->usesVault !== (bool) config('ai_credentials.vault.enabled')) {
            throw new KeyVaultUnavailableException('Credential and deployment modes do not match.');
        }

        if (! $credentials->usesVault) {
            return $this->clientOptions();
        }

        $vault = app(PrivateVaultClient::class);
        $options = $vault->options();
        $vault->guardPrismRequests();
        $options['headers'] += [
            'X-Vault-Team' => (string) $credentials->teamId,
            'X-Vault-Credential' => $credentials->version,
            'X-Vault-Provider' => $credentials->provider,
        ];

        return $options;
    }

    /**
     * For requests built with the HTTP client. Besides the client options, a team's
     * key is refused for any host but its provider's, whatever URL the caller built
     * or a provider response supplied.
     */
    public function secure(PendingRequest $http, AiProviderCredentials $credentials): PendingRequest
    {
        $http->withOptions($this->clientOptionsFor($credentials));
        if ($credentials->source !== AiCredentialSource::Team) {
            return $http;
        }

        if ($credentials->usesVault) {
            return $http->withRequestMiddleware(app(PrivateVaultClient::class)->guard(...));
        }

        $allowedHost = AiKeyProvider::from($credentials->provider)->host();

        return $http->withRequestMiddleware(static function (RequestInterface $request) use ($allowedHost): RequestInterface {
            $uri = $request->getUri();

            if ($uri->getScheme() !== 'https' || strtolower($uri->getHost()) !== $allowedHost) {
                throw new UntrustedProviderHostException($uri->getHost(), $allowedHost);
            }

            return $request;
        });
    }

    /**
     * Redirects are never followed: only the Authorization header is dropped when a
     * redirect changes host, x-api-key and x-goog-api-key would be sent along.
     *
     * @return array<string, mixed>
     */
    public function clientOptions(): array
    {
        $options = [
            'allow_redirects' => false,
            'verify' => true,
        ];

        if ($this->requiresPostQuantum()) {
            $options['curl'] = [
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_3,
                CURLOPT_SSL_EC_CURVES => self::POST_QUANTUM_GROUP,
            ];
        }

        return $options;
    }

    public function requiresPostQuantum(): bool
    {
        return (bool) config('ai_credentials.transport.require_post_quantum_outbound', false);
    }

    /**
     * Whether the TLS library behind PHP's curl can negotiate the post-quantum group.
     */
    public function supportsPostQuantum(): bool
    {
        if (preg_match('/^OpenSSL\/(\d+\.\d+\.\d+)/', $this->tlsLibrary(), $matches) !== 1) {
            return false;
        }

        return version_compare($matches[1], self::MINIMUM_OPENSSL_VERSION, '>=');
    }

    public function tlsLibrary(): string
    {
        $version = curl_version();

        return is_array($version) ? (string) ($version['ssl_version'] ?? 'unknown') : 'unknown';
    }
}
