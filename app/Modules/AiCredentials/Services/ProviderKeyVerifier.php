<?php

namespace App\Modules\AiCredentials\Services;

use App\Enums\ExternalServiceMode;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\KeyVerificationResult;
use App\Modules\AiCredentials\Support\SecretRedactor;
use App\Modules\AiCredentials\Support\SecretString;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Asks the provider whether a key works before it is stored, with a request that
 * costs nothing: listing models. Only the status code is read; the provider's
 * response body never leaves this class, because providers echo parts of the key.
 */
class ProviderKeyVerifier
{
    public function __construct(
        private readonly ProviderTransport $transport,
        private readonly SecretRedactor $redactor,
        private readonly KeyDeployment $deployment,
    ) {}

    public function verify(AiKeyProvider $provider, SecretString $key): KeyVerificationResult
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            // The mock accepts any key. Where the deployment guarantees are required
            // that must never count as the provider's answer.
            if ($this->deployment->requiresGuarantees()) {
                return KeyVerificationResult::Unavailable;
            }

            return str_contains(strtolower($key->reveal()), 'invalid')
                ? KeyVerificationResult::Rejected
                : KeyVerificationResult::Valid;
        }

        $this->redactor->remember($key->reveal());

        $attempts = max(1, (int) config('ai_credentials.verification.retries', 3));
        $delay = (int) config('ai_credentials.verification.retry_delay_milliseconds', 250);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $status = $this->request($provider, $key);

            if ($status !== null && $status < 500) {
                return $this->resultFor($provider, $status);
            }

            if ($attempt < $attempts) {
                Sleep::for($delay * 2 ** ($attempt - 1))->milliseconds();
            }
        }

        return KeyVerificationResult::Unavailable;
    }

    /**
     * @return int|null the HTTP status, or null when the provider could not be reached
     */
    private function request(AiKeyProvider $provider, SecretString $key): ?int
    {
        try {
            return Http::withOptions($this->transport->clientOptions())
                ->timeout((int) config('ai_credentials.verification.timeout_seconds', 10))
                ->connectTimeout(5)
                ->acceptJson()
                ->withHeaders($this->headers($provider, $key))
                ->get($provider->verificationUrl())
                ->status();
        } catch (ConnectionException) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(AiKeyProvider $provider, SecretString $key): array
    {
        return match ($provider) {
            AiKeyProvider::OpenAI => ['Authorization' => 'Bearer '.$key->reveal()],
            AiKeyProvider::Anthropic => ['x-api-key' => $key->reveal(), 'anthropic-version' => '2023-06-01'],
            AiKeyProvider::Gemini => ['x-goog-api-key' => $key->reveal()],
        };
    }

    private function resultFor(AiKeyProvider $provider, int $status): KeyVerificationResult
    {
        return match (true) {
            $status >= 200 && $status < 300 => KeyVerificationResult::Valid,
            $status === 401 => KeyVerificationResult::Rejected,
            // Gemini answers 400 API_KEY_INVALID for an unknown key.
            $status === 400 && $provider === AiKeyProvider::Gemini => KeyVerificationResult::Rejected,
            $status === 403 => KeyVerificationResult::InsufficientPermissions,
            default => KeyVerificationResult::Unavailable,
        };
    }
}
