<?php

use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\KeyVerificationResult;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\ProviderKeyVerifier;
use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiCredentials\Support\SecretRedactor;
use App\Modules\AiCredentials\Support\SecretString;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const VERIFIER_KEY = 'sk-proj-VERIFYa1b2c3d4e5f6g7h8i9j0k1l2m3n4o5';

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
});

function verifyKey(AiKeyProvider $provider, string $key = VERIFIER_KEY): KeyVerificationResult
{
    return app(ProviderKeyVerifier::class)->verify($provider, new SecretString($key));
}

test('mock mode accepts keys without contacting a provider', function () {
    useAiCredentialKeys();
    config(['external_services.mode' => 'mock']);
    Http::fake();

    expect(verifyKey(AiKeyProvider::OpenAI))->toBe(KeyVerificationResult::Valid)
        ->and(verifyKey(AiKeyProvider::Gemini, 'AIza-this-key-is-INVALID-for-the-mock'))->toBe(KeyVerificationResult::Rejected);

    Http::assertNothingSent();
});

test('where the deployment guarantees are required, the mock never counts as the provider\'s answer', function () {
    useAiCredentialKeys();
    config(['external_services.mode' => 'mock', 'ai_credentials.require_deployment_guarantees' => true]);
    Http::fake();

    expect(verifyKey(AiKeyProvider::OpenAI))->toBe(KeyVerificationResult::Unavailable);

    config(['ai_credentials.require_deployment_guarantees' => false]);
    $this->app->detectEnvironment(fn (): string => 'production');

    expect(verifyKey(AiKeyProvider::OpenAI))->toBe(KeyVerificationResult::Unavailable);

    Http::assertNothingSent();
});

test('live mode asks the provider with the key in the header that provider expects, and never in the URL', function (AiKeyProvider $provider, string $url, string $header, string $value) {
    config(['external_services.mode' => 'live']);
    Http::fake([$provider->host().'/*' => Http::response(['data' => []], 200)]);

    expect(verifyKey($provider))->toBe(KeyVerificationResult::Valid);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === $url
        && $request->hasHeader($header, $value)
        && ! str_contains($request->url(), 'VERIFY'));
})->with([
    'OpenAI' => [AiKeyProvider::OpenAI, 'https://api.openai.com/v1/models', 'Authorization', 'Bearer '.VERIFIER_KEY],
    'Anthropic' => [AiKeyProvider::Anthropic, 'https://api.anthropic.com/v1/models', 'x-api-key', VERIFIER_KEY],
    'Gemini' => [AiKeyProvider::Gemini, 'https://generativelanguage.googleapis.com/v1beta/models', 'x-goog-api-key', VERIFIER_KEY],
]);

test('client errors are answered without a retry', function (AiKeyProvider $provider, int $status, KeyVerificationResult $expected) {
    config(['external_services.mode' => 'live']);
    Http::fake([$provider->host().'/*' => Http::response(['error' => 'Incorrect API key provided: '.VERIFIER_KEY], $status)]);

    expect(verifyKey($provider))->toBe($expected);

    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
})->with([
    'OpenAI unknown key' => [AiKeyProvider::OpenAI, 401, KeyVerificationResult::Rejected],
    'Anthropic unknown key' => [AiKeyProvider::Anthropic, 401, KeyVerificationResult::Rejected],
    'Gemini unknown key, which Google answers with 400' => [AiKeyProvider::Gemini, 400, KeyVerificationResult::Rejected],
    'OpenAI bad request says nothing about the key' => [AiKeyProvider::OpenAI, 400, KeyVerificationResult::Unavailable],
    'OpenAI restricted key' => [AiKeyProvider::OpenAI, 403, KeyVerificationResult::InsufficientPermissions],
    'Gemini API not enabled for the key' => [AiKeyProvider::Gemini, 403, KeyVerificationResult::InsufficientPermissions],
    'rate limited' => [AiKeyProvider::Anthropic, 429, KeyVerificationResult::Unavailable],
    'not found' => [AiKeyProvider::OpenAI, 404, KeyVerificationResult::Unavailable],
]);

test('server errors are retried with growing pauses and then reported as unavailable', function () {
    config(['external_services.mode' => 'live', 'ai_credentials.verification.retry_delay_milliseconds' => 250]);
    Http::fake(['api.openai.com/*' => Http::response('upstream down', 503)]);

    expect(verifyKey(AiKeyProvider::OpenAI))->toBe(KeyVerificationResult::Unavailable);

    Http::assertSentCount(3);
    Sleep::assertSequence([
        Sleep::for(250)->milliseconds(),
        Sleep::for(500)->milliseconds(),
    ]);
});

test('a server error followed by an answer uses the answer', function () {
    config(['external_services.mode' => 'live']);
    Http::fake(['api.anthropic.com/*' => Http::sequence()->pushStatus(500)->pushStatus(502)->pushStatus(401)]);

    expect(verifyKey(AiKeyProvider::Anthropic))->toBe(KeyVerificationResult::Rejected);

    Http::assertSentCount(3);
});

test('an unreachable provider is retried and then reported as unavailable', function () {
    config(['external_services.mode' => 'live']);
    $attempts = 0;
    Http::fake(function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('cURL error 35: TLS handshake failed');
    });

    expect(verifyKey(AiKeyProvider::Gemini))->toBe(KeyVerificationResult::Unavailable)
        ->and($attempts)->toBe(3);
});

test('requests that carry a team key never follow redirects and verify certificates; hybrid key exchange is added only where an operator requires it', function () {
    expect((require config_path('ai_credentials.php'))['transport']['require_post_quantum_outbound'])->toBeFalse()
        ->and(app(ProviderTransport::class)->requiresPostQuantum())->toBeFalse()
        ->and(app(ProviderTransport::class)->clientOptions())->toBe(['allow_redirects' => false, 'verify' => true]);

    config(['ai_credentials.transport.require_post_quantum_outbound' => true]);

    expect(app(ProviderTransport::class)->clientOptions())->toBe([
        'allow_redirects' => false,
        'verify' => true,
        'curl' => [
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_3,
            CURLOPT_SSL_EC_CURVES => 'X25519MLKEM768',
        ],
    ]);
});

test('the key is verified over the same connection rules it is later used with', function (bool $hybridTls) {
    config(['external_services.mode' => 'live', 'ai_credentials.transport.require_post_quantum_outbound' => $hybridTls]);
    Http::fake(['api.openai.com/*' => Http::response(['data' => []], 200)]);
    $options = null;
    Http::globalOptions([]);
    Http::globalRequestMiddleware(fn ($request) => $request);

    $verifier = new ProviderKeyVerifier(
        new class($options) extends ProviderTransport
        {
            public function __construct(public ?array &$seen) {}

            public function clientOptions(): array
            {
                return $this->seen = parent::clientOptions();
            }
        },
        app(SecretRedactor::class),
        app(KeyDeployment::class),
    );

    expect($verifier->verify(AiKeyProvider::OpenAI, new SecretString(VERIFIER_KEY)))->toBe(KeyVerificationResult::Valid)
        ->and($options['allow_redirects'])->toBeFalse()
        ->and($options['verify'])->toBeTrue()
        ->and(isset($options['curl']))->toBe($hybridTls);
})->with(['verified HTTPS, the default' => [false], 'hybrid TLS required' => [true]]);
