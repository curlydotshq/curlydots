<?php

use App\Models\Team;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Exceptions\MissingAiPriceException;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('external_services.mode', 'live');
    // Newest first, so taking the last entry or the first one would both be wrong.
    config()->set('ai_usage.prices.openai.test-model', [
        ['from' => '2027-01-01', 'input' => 3.00, 'cached_input' => 0.30, 'output' => 4.00],
        ['from' => '2026-01-01', 'input' => 1.00, 'cached_input' => 0.10, 'output' => 2.00],
        ['from' => '2025-01-01', 'input' => 9.00, 'cached_input' => 0.90, 'output' => 9.00],
    ]);
    config()->set('billing.enabled', true);
    config()->set('ai_usage.markup_percent', 10);
    config()->set('ai_usage.batch_price_percent', 50);
});

/**
 * @return array<string, mixed>
 */
function recordTestUsage(AiProcessingMode $mode, AiCredentialSource $source = AiCredentialSource::Platform, AiUsageStatus $status = AiUsageStatus::Succeeded, ?CarbonImmutable $requestedAt = null, string $model = 'test-model'): array
{
    return app(AiUsageRecorder::class)->record(
        context: new AiUsageContext(teamId: Team::factory()->create()->id, languageCode: 'de'),
        provider: 'openai',
        model: $model,
        processingMode: $mode,
        credentialSource: $source,
        status: $status,
        usage: new AiTokenUsage(inputTokens: 1000, cachedInputTokens: 400, outputTokens: 100),
        requestedAt: $requestedAt,
    )->only(['list_price_usd_micros', 'provider_cost_usd_micros', 'billed_usd_micros']);
}

it('prices a batch with the standard prices in effect when it was sent, not when its results arrived', function () {
    Carbon::setTestNow('2027-01-01 00:30:00');

    // 600 uncached × $1 + 400 cached × $0.10 + 100 output × $2 = 840 micro-USD.
    expect(recordTestUsage(AiProcessingMode::Batch, requestedAt: CarbonImmutable::parse('2026-12-31 23:30:00')))->toBe([
        'list_price_usd_micros' => 840,
        'provider_cost_usd_micros' => 420,
        'billed_usd_micros' => 924,
    ]);
    // Sent now: 600 × $3 + 400 × $0.30 + 100 × $4 = 2,320.
    expect(recordTestUsage(AiProcessingMode::Standard))->toBe([
        'list_price_usd_micros' => 2320,
        'provider_cost_usd_micros' => 2320,
        'billed_usd_micros' => 2552,
    ]);
});

it('charges nothing for failed requests and nothing on a team key, but keeps the list price', function () {
    Carbon::setTestNow('2026-06-01');

    expect(recordTestUsage(AiProcessingMode::Standard, status: AiUsageStatus::Failed))->toBe([
        'list_price_usd_micros' => 840,
        'provider_cost_usd_micros' => 840,
        'billed_usd_micros' => 0,
    ])->and(recordTestUsage(AiProcessingMode::Batch, AiCredentialSource::Team))->toBe([
        'list_price_usd_micros' => 840,
        'provider_cost_usd_micros' => 0,
        'billed_usd_micros' => 0,
    ]);
});

it('costs and bills nothing for a mock request, but keeps the list price', function () {
    config()->set('external_services.mode', 'mock');
    Carbon::setTestNow('2026-06-01');

    expect(recordTestUsage(AiProcessingMode::Standard))->toBe([
        'list_price_usd_micros' => 840,
        'provider_cost_usd_micros' => 0,
        'billed_usd_micros' => 0,
    ]);
});

it('still records a request for a model without a price and reports the gap', function () {
    Exceptions::fake();

    expect(recordTestUsage(AiProcessingMode::Standard, model: 'unpriced-model'))->toBe([
        'list_price_usd_micros' => 0,
        'provider_cost_usd_micros' => 0,
        'billed_usd_micros' => 0,
    ]);
    Exceptions::assertReported(MissingAiPriceException::class);
});

it('keeps the credential error codes a team key reports, and hides unknown ones', function (string $errorCode, string $stored) {
    $record = app(AiUsageRecorder::class)->record(
        context: new AiUsageContext(teamId: Team::factory()->create()->id),
        provider: 'openai',
        model: 'test-model',
        processingMode: AiProcessingMode::Standard,
        credentialSource: AiCredentialSource::Team,
        status: AiUsageStatus::Failed,
        usage: new AiTokenUsage,
        errorCode: $errorCode,
    );

    expect($record->error_code)->toBe($stored);
})->with([
    ['plan_required', 'plan_required'],
    ['key_rejected', 'key_rejected'],
    ['Your plan does not include this', 'provider_error'],
]);
