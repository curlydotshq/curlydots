<?php

use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Exceptions\UntrustedProviderHostException;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\PrivateVaultClient;
use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Services\AiBatch\AiBatchGatewayFactory;
use App\Modules\Translations\Services\AiBatch\AiBatchState;
use App\Modules\Translations\Services\AiBatch\MockAiBatchGateway;
use App\Modules\Translations\Services\AiTranslationClient;
use App\Modules\Translations\Services\AiTranslationRequestFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'external_services.mode' => 'mock',
        'ai_credentials.enabled' => true,
        'ai_credentials.process_role' => 'worker',
        'ai_credentials.vault.enabled' => true,
        'ai_credentials.vault.url' => 'https://vault.test:8443/',
        'ai_credentials.vault.ca' => __FILE__,
        'ai_credentials.vault.cert' => __DIR__.'/TeamAiCredentialResolverTest.php',
        'ai_credentials.vault.key' => __DIR__.'/TeamKeyPipelineLeakTest.php',
    ]);
    Http::preventStrayRequests();
});

test('Prism and batch calls send only the reference to the vault with mutual TLS', function (string $provider, string $standardPath, string $batchId, string $batchPath) {
    config([
        "prism.providers.$provider.api_key" => 'platform-canary',
        "prism.providers.$provider.url" => 'https://platform-canary.test/v1',
        'prism.providers.openai.organization' => 'platform-canary',
        'prism.providers.openai.project' => 'platform-canary',
        'prism.providers.anthropic.anthropic_beta' => 'platform-canary',
        'ai_translation.models.gemini' => 'gemini-test',
    ]);
    $this->mock(KeyDeployment::class)->shouldReceive('canUseKeys')->andReturnTrue();
    $stored = TeamAiProviderKey::factory()->create(['provider' => $provider, 'encrypted_key' => null]);
    $options = [];
    Http::fake(function (Request $request, array $settings) use (&$options) {
        $options[] = $settings;

        return $request->method() === 'POST'
            ? Http::response(['error' => ['message' => 'bad request']], 400)
            : Http::response(['status' => 'validating', 'processing_status' => 'in_progress', 'state' => 'PENDING']);
    });

    expect(fn () => app(AiTranslationClient::class)->translate('Translate', new AiUsageContext($stored->team_id)))
        ->toThrow(AiProviderRequestException::class);
    $credentials = app(AiCredentialResolver::class)->forSource($stored->team_id, AiCredentialSource::Team, $provider, $stored->version);
    expect(fn () => $credentials->apiKey())->toThrow(LogicException::class);
    $gateway = app(AiBatchGatewayFactory::class)->gateway($provider, $credentials);
    expect($gateway->state($credentials, $batchId))->toBe(AiBatchState::InProgress);

    Http::assertSentCount(2);
    foreach ([$standardPath, $batchPath] as $index => $path) {
        $request = Http::recorded()[$index][0];
        expect($request->url())->toBe('https://vault.test:8443'.$path)
            ->and($request->header('X-Vault-Mode'))->toBe(['mock'])
            ->and($request->header('X-Vault-Provider'))->toBe([$provider])
            ->and($request->header('X-Vault-Team'))->toBe([(string) $stored->team_id])
            ->and($request->header('X-Vault-Credential'))->toBe([$stored->version])
            ->and($request->hasHeader('Authorization'))->toBeFalse()
            ->and($request->hasHeader('x-api-key'))->toBeFalse()
            ->and($request->hasHeader('x-goog-api-key'))->toBeFalse()
            ->and(json_encode($request->headers()).$request->body())->not->toContain('platform-canary')
            ->and($options[$index])->toMatchArray([
                'verify' => config('ai_credentials.vault.ca'),
                'cert' => config('ai_credentials.vault.cert'),
                'ssl_key' => config('ai_credentials.vault.key'),
                'proxy' => '',
                'allow_redirects' => false,
            ]);
    }
})->with([
    ['openai', '/v1/responses', 'batch_1', '/v1/batches/batch_1'],
    ['anthropic', '/v1/messages', 'msgbatch_1', '/v1/messages/batches/msgbatch_1'],
    ['gemini', '/v1beta/models/gemini-test:generateContent', 'batches/abc', '/v1beta/batches/abc'],
]);

test('platform requests retain their own config and mock gateway after a vault request', function () {
    config(['prism.providers.openai.url' => 'https://platform.test/v1']);
    $factory = app(AiTranslationRequestFactory::class);
    $remote = new AiProviderCredentials('openai', AiCredentialSource::Team, null, 17, (string) Str::ulid());
    $factory->pendingRequest('Translate', $remote);
    $platform = new AiProviderCredentials('openai', AiCredentialSource::Platform, 'platform-key');
    $request = $factory->pendingRequest('Translate', $platform);
    expect($request->toRequest()->clientOptions())->toBe(['allow_redirects' => false])
        ->and($request->provider()->url)->toBe('https://platform.test/v1')
        ->and($request->provider()->apiKey)->toBe('platform-key')
        ->and(app(AiBatchGatewayFactory::class)->gateway('openai', $platform))->toBeInstanceOf(MockAiBatchGateway::class);
});

test('resolver refuses incompatible storage or process roles without platform fallback', function (?string $ciphertext, bool $enabled, string $role) {
    config(['ai_credentials.vault.enabled' => $enabled, 'ai_credentials.process_role' => $role]);
    $stored = TeamAiProviderKey::factory()->create(['encrypted_key' => $ciphertext]);
    $resolver = app(AiCredentialResolver::class);
    expect(fn () => $resolver->forTeam($stored->team_id))->toThrow(AiCredentialsUnavailableException::class)
        ->and(fn () => $resolver->forSource($stored->team_id, AiCredentialSource::Team, 'openai', $stored->version))
        ->toThrow(AiCredentialsUnavailableException::class);
})->with([[null, false, 'worker'], ['local', true, 'worker'], [null, true, 'web']]);

test('the final request cannot escape the vault origin through the SDK or batch URL', function () {
    $credentials = new AiProviderCredentials('gemini', AiCredentialSource::Team, null, 17, (string) Str::ulid());
    config(['ai_translation.models.gemini' => 'https://untrusted.test/model']);
    Http::fake();
    $pending = app(AiTranslationRequestFactory::class)->pendingRequest('Translate', $credentials);
    expect(fn () => $pending->asStructured())->toThrow(UntrustedProviderHostException::class);
    $http = app(ProviderTransport::class)->secure(Http::acceptJson(), $credentials);
    expect(fn () => $http->get('https://vault.test:9999/v1/models'))->toThrow(UntrustedProviderHostException::class);
    Http::assertNothingSent();
});

test('mutation returns terminal rejection but sanitizes malformed or unsuccessful responses without retrying', function () {
    config(['external_services.mode' => 'live']);
    Http::fakeSequence()->push(['status' => 'rejected'])->push(['error' => 'secret'])->push('secret', 503)->push('secret', 400);
    $client = app(PrivateVaultClient::class);
    $payload = ['envelope' => 'secret'];
    expect($client->mutate($payload))->toBe(['status' => 'rejected']);
    foreach (range(1, 3) as $attempt) {
        expect(fn () => $client->mutate($payload))->toThrow(function (KeyVaultUnavailableException $exception) {
            expect($exception->getPrevious())->toBeNull()->and($exception->getMessage())->not->toContain('secret');
        });
    }
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === 'https://vault.test:8443/credentials'
        && $request->hasHeader('X-Vault-Mode', 'live') && $request->isJson() && $request->data() === $payload);
});

test('invalid vault configuration fails closed', function (string $key, mixed $value) {
    config(['ai_credentials.'.$key => $value]);
    expect(fn () => app(PrivateVaultClient::class)->options())->toThrow(KeyVaultUnavailableException::class);
})->with([
    ['vault.url', 'http://vault.test'],
    ['vault.url', 'https://user@vault.test'],
    ['vault.url', 'https://vault.test/path'],
    ['vault.url', 'https://vault.test?query'],
    ['vault.url', 'https://vault.test#fragment'],
    ['vault.key', ''],
    ['vault.enabled', false],
    ['process_role', 'web'],
]);
