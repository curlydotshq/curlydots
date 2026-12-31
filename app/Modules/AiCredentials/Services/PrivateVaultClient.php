<?php

namespace App\Modules\AiCredentials\Services;

use App\Enums\ExternalServiceMode;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Exceptions\UntrustedProviderHostException;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;
use Throwable;

#[Singleton]
final class PrivateVaultClient
{
    private bool $guardInstalled = false;

    public function url(): string
    {
        $url = config('ai_credentials.vault.url');

        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! preg_match('~^https://(?:[a-zA-Z0-9.-]+|\[[a-fA-F0-9:]+\])(?::[0-9]{1,5})?/?$~D', $url)
            || parse_url($url, PHP_URL_PORT) === 0) {
            throw new KeyVaultUnavailableException('The private vault requires an HTTPS origin.');
        }

        return rtrim($url, '/');
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        if (! config('ai_credentials.vault.enabled') || config('ai_credentials.process_role') !== 'worker') {
            throw new KeyVaultUnavailableException('Only vault workers may access the private vault.');
        }

        $this->url();

        return [
            'verify' => $this->file('ca'),
            'cert' => $this->file('cert'),
            'ssl_key' => $this->file('key'),
            'proxy' => '',
            'allow_redirects' => false,
            'headers' => ['X-Vault-Mode' => ExternalServiceMode::current()->value],
        ];
    }

    /**
     * Prism creates its own PendingRequest. Check the final destination and strip
     * SDK auth there too, without retaining a team's credentials in the worker.
     */
    public function guardPrismRequests(): void
    {
        if ($this->guardInstalled) {
            return;
        }

        Http::globalRequestMiddleware(fn (RequestInterface $request): RequestInterface => $request->hasHeader('X-Vault-Credential')
            ? $this->guard($request)
            : $request);
        $this->guardInstalled = true;
    }

    public function guard(RequestInterface $request): RequestInterface
    {
        $origin = new Uri($this->url());
        $uri = $request->getUri();
        if ($uri->getScheme() !== 'https' || $uri->getAuthority() !== $origin->getAuthority()) {
            throw new UntrustedProviderHostException($uri->getHost(), $origin->getHost());
        }

        return $request->withoutHeader('Authorization')->withoutHeader('x-api-key')->withoutHeader('x-goog-api-key');
    }

    private function file(string $name): string
    {
        $path = config('ai_credentials.vault.'.$name);
        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            throw new KeyVaultUnavailableException('Missing private vault TLS material.');
        }

        return $path;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function mutate(#[SensitiveParameter] array $payload): array
    {
        try {
            $response = Http::withOptions($this->options())->withRequestMiddleware($this->guard(...))->timeout(15)->acceptJson()->asJson()
                ->post($this->url().'/credentials', $payload);
            $body = $response->json();
            if ($response->ok() && is_array($body) && is_string($body['status'] ?? null) && $body['status'] !== '') {
                return $body;
            }
        } catch (Throwable) {
            // Neither an HTTP exception nor its previous exception may retain the payload.
        }

        throw new KeyVaultUnavailableException('The private vault mutation failed.');
    }
}
