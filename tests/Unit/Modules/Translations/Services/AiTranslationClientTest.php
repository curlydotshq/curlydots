<?php

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\UnrestrictedAiSpendGate;
use App\Modules\Translations\Exceptions\AiOutputTruncatedException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Services\AiTranslationClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

uses(RefreshDatabase::class);

function structuredTranslationResponse(string $value, Usage $usage): StructuredResponse
{
    return new StructuredResponse(
        steps: new Collection,
        text: '',
        structured: ['translated_value' => $value],
        finishReason: FinishReason::Stop,
        usage: $usage,
        meta: new Meta('resp_123', 'gpt-6.1-terra'),
    );
}

test('translation configuration has no single model override', function (): void {
    expect(require base_path('config/ai_translation.php'))->not->toHaveKey('model');
});

test('it returns a mock translation by default and records it as a standard request', function (): void {
    config()->set('external_services.mode', null);
    config()->set('external_services.ai_translation.mock_prefix', '[mock] ');
    $team = Team::factory()->create();

    Prism::shouldReceive('structured')->never();

    $response = app(AiTranslationClient::class)->translate(
        '<translation_request><text_to_translate>Hello &amp; welcome</text_to_translate></translation_request>',
        new AiUsageContext(teamId: $team->id, languageCode: 'de'),
    );

    expect(json_decode($response, true))->toBe(['translated_value' => '[mock] Hello & welcome']);
    $record = AiUsageRecord::query()->sole();
    expect($record->team_id)->toBe($team->id)
        ->and($record->processing_mode)->toBe(AiProcessingMode::Standard)
        ->and($record->status)->toBe(AiUsageStatus::Succeeded)
        ->and($record->input_tokens)->toBeGreaterThan(0);
});

test('it uses the configured model per provider in live mode and records list price, cost and billed amount', function (): void {
    config()->set('billing.enabled', true);
    app()->instance(AiSpendGate::class, new UnrestrictedAiSpendGate);
    config()->set('external_services.mode', 'live');
    config()->set('ai_translation.provider', 'openai');
    config()->set('ai_translation.model', 'gpt-5.1');
    config()->set('ai_translation.reasoning_effort', 'medium');
    $team = Team::factory()->create();

    $fake = Prism::fake([
        structuredTranslationResponse('Bonjour', new Usage(promptTokens: 800, completionTokens: 200, cacheReadInputTokens: 200, thoughtTokens: 50)),
    ]);
    $prompt = '<translation_request><text_to_translate>Hello</text_to_translate></translation_request>';

    $response = app(AiTranslationClient::class)->translate($prompt, new AiUsageContext(teamId: $team->id, translationKeyId: null, languageCode: 'fr'));

    expect(json_decode($response, true))->toBe(['translated_value' => 'Bonjour']);
    $fake->assertRequest(function (array $requests) use ($prompt): void {
        expect($requests)->toHaveCount(1)
            ->and($requests[0]->model())->toBe('gpt-6.1-terra')
            ->and($requests[0]->prompt())->toBe($prompt)
            ->and($requests[0]->providerOptions())->toBe(['reasoning' => ['effort' => 'medium']]);
    });

    // 800 uncached × $1 + 200 cached × $0.05 + 200 output × $5 per 1M tokens = 1,810 micro-USD.
    $record = AiUsageRecord::query()->sole();
    expect($record->only(['provider', 'model', 'input_tokens', 'cached_input_tokens', 'output_tokens', 'reasoning_tokens', 'list_price_usd_micros', 'provider_cost_usd_micros', 'billed_usd_micros', 'provider_request_id']))->toBe([
        'provider' => 'openai',
        'model' => 'gpt-6.1-terra',
        'input_tokens' => 1000,
        'cached_input_tokens' => 200,
        'output_tokens' => 200,
        'reasoning_tokens' => 50,
        'list_price_usd_micros' => 1810,
        'provider_cost_usd_micros' => 1810,
        'billed_usd_micros' => 2082,
        'provider_request_id' => 'resp_123',
    ]);
});

test('each provider gets its own model instead of the OpenAI one', function (): void {
    config()->set('external_services.mode', 'live');
    config()->set('ai_translation.provider', 'anthropic');
    $team = Team::factory()->create();
    $fake = Prism::fake([structuredTranslationResponse('Hallo', new Usage(10, 5))]);

    app(AiTranslationClient::class)->translate('<text_to_translate>Hello</text_to_translate>', new AiUsageContext(teamId: $team->id));

    $fake->assertRequest(fn (array $requests) => expect($requests[0]->model())->toBe('claude-sonnet-5-5'));
    expect(AiUsageRecord::query()->sole()->only(['provider', 'model']))->toBe(['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5']);
});

test('a response cut off at the output cap is a truncation that keeps the provider cost and bills nothing', function (string $provider, int $cachedInputTokens, int $expectedCost): void {
    config()->set('external_services.mode', 'live');
    config()->set('ai_translation.provider', $provider);
    config()->set("prism.providers.{$provider}.api_key", 'platform-test-key');
    $team = Team::factory()->create();
    Http::fake(fn () => Http::response(truncatedProviderResponse($provider)));

    $translate = fn () => app(AiTranslationClient::class)->translate('<text_to_translate>Hello</text_to_translate>', new AiUsageContext(teamId: $team->id));

    expect($translate)->toThrow(AiOutputTruncatedException::class);
    Http::assertSentCount(1);
    expect(AiUsageRecord::query()->sole()->only(['status', 'error_code', 'input_tokens', 'cached_input_tokens', 'output_tokens', 'reasoning_tokens', 'list_price_usd_micros', 'provider_cost_usd_micros', 'billed_usd_micros']))->toBe([
        'status' => AiUsageStatus::Failed,
        'error_code' => 'output_truncated',
        'input_tokens' => 1000,
        'cached_input_tokens' => $cachedInputTokens,
        'output_tokens' => 4000,
        'reasoning_tokens' => 3900,
        'list_price_usd_micros' => $expectedCost,
        'provider_cost_usd_micros' => $expectedCost,
        'billed_usd_micros' => 0,
    ]);
})->with([
    // Prism throws before returning usage: 800 × $1 + 200 × $0.05 + 4,000 × $5 per 1M tokens.
    'OpenAI max_output_tokens' => ['openai', 200, 20_810],
    // Prism throws before returning usage: 1,000 × $0.30 + 4,000 × $2.50.
    'Gemini MAX_TOKENS after thinking' => ['gemini', 0, 10_300],
    // Prism returns a Length response: 1,000 × $2 + 4,000 × $10.
    'Anthropic max_tokens' => ['anthropic', 0, 42_000],
]);

test('it does not use mock translations in production even when mock mode is configured', function (): void {
    config()->set('app.env', 'production');
    config()->set('external_services.mode', 'mock');
    config()->set('ai_translation.provider', 'openai');
    $team = Team::factory()->create();
    $fake = Prism::fake([structuredTranslationResponse('Bonjour', new Usage(10, 5))]);

    $response = app(AiTranslationClient::class)->translate('<text_to_translate>Hello</text_to_translate>', new AiUsageContext(teamId: $team->id));

    expect(json_decode($response, true))->toBe(['translated_value' => 'Bonjour']);
    $fake->assertCallCount(1);
});

test('a rejected team key is reported, charges nothing and never reaches the exception message', function (): void {
    config()->set('external_services.mode', 'live');
    $team = Team::factory()->create();
    $resolver = new class implements AiCredentialResolver
    {
        public int $rejections = 0;

        public function forTeam(int $teamId): AiProviderCredentials
        {
            return new AiProviderCredentials('openai', AiCredentialSource::Team, 'sk-team-canary', $teamId);
        }

        public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials
        {
            return $this->forTeam((int) $teamId);
        }

        public function reportRejected(AiProviderCredentials $credentials): void
        {
            $this->rejections++;
        }
    };
    app()->instance(AiCredentialResolver::class, $resolver);
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Incorrect API key provided: sk-team-canary']], 401)]);

    $translate = fn () => app(AiTranslationClient::class)->translate('<text_to_translate>Hello</text_to_translate>', new AiUsageContext(teamId: $team->id));

    expect($translate)->toThrow(function (AiProviderRequestException $exception): void {
        expect($exception->errorCode)->toBe('http_401')
            ->and($exception->getMessage())->not->toContain('sk-team-canary')
            ->and($exception->getPrevious())->toBeNull();
    });
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer sk-team-canary')
        && str_starts_with($request->url(), 'https://api.openai.com/v1/'));
    expect($resolver->rejections)->toBe(1)
        ->and(AiUsageRecord::query()->sole()->only(['credential_source', 'status', 'error_code', 'provider_cost_usd_micros', 'billed_usd_micros']))->toBe([
            'credential_source' => AiCredentialSource::Team,
            'status' => AiUsageStatus::Failed,
            'error_code' => 'http_401',
            'provider_cost_usd_micros' => 0,
            'billed_usd_micros' => 0,
        ]);
});
