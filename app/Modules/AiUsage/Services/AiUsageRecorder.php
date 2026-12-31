<?php

namespace App\Modules\AiUsage\Services;

use App\Enums\ExternalServiceMode;
use App\Models\Project;
use App\Models\Team;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Exceptions\MissingAiPriceException;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Translations\Models\TranslationKey;
use Carbon\CarbonInterface;

/**
 * Writes one ledger row per provider request and freezes its three amounts:
 * the provider's published standard price for the model when the request was sent
 * (no batch or other discounts), what the provider charges in this mode (nothing on
 * a team's own key), and what the team is charged (list price plus markup, only for
 * successful requests on the platform's key, and nothing while billing is disabled). Mock requests keep their list price
 * for reference but cost and are billed nothing. A request that is not billable
 * (a batch result that arrived after its fallback was already paid for) keeps
 * what the provider charged and bills nothing.
 */
class AiUsageRecorder
{
    public function __construct(private AiPriceList $prices) {}

    public function record(
        AiUsageContext $context,
        string $provider,
        string $model,
        AiProcessingMode $processingMode,
        AiCredentialSource $credentialSource,
        AiUsageStatus $status,
        AiTokenUsage $usage,
        ?string $providerRequestId = null,
        ?string $errorCode = null,
        ?int $durationMs = null,
        ?CarbonInterface $requestedAt = null,
        bool $billable = true,
    ): AiUsageRecord {
        $listPrice = $this->prices->listPriceUsdMicros($provider, $model, $usage, $requestedAt ?? now());

        $usesPlatformKey = $credentialSource === AiCredentialSource::Platform;

        if ($listPrice === null) {
            // Teams choose any model for their own key, and nothing is billed for it.
            if ($usesPlatformKey) {
                report(new MissingAiPriceException($provider, $model));
            }

            $listPrice = 0;
        }

        $isMock = ExternalServiceMode::current()->usesMocks();
        $providerCost = match (true) {
            ! $usesPlatformKey || $isMock => 0,
            $processingMode === AiProcessingMode::Batch => (int) round($listPrice * (int) config('ai_usage.batch_price_percent', 50) / 100),
            default => $listPrice,
        };
        $billed = config('billing.enabled') && $billable && $usesPlatformKey && ! $isMock && $status === AiUsageStatus::Succeeded
            ? (int) round($listPrice * (100 + (int) config('ai_usage.markup_percent')) / 100)
            : 0;

        $teamId = $context->teamId !== null && Team::query()->whereKey($context->teamId)->sharedLock()->exists()
            ? $context->teamId
            : null;
        $projectId = $context->projectId !== null && Project::query()->whereKey($context->projectId)->sharedLock()->exists()
            ? $context->projectId
            : null;
        $translationKeyId = $projectId !== null && $context->translationKeyId !== null && TranslationKey::query()->whereKey($context->translationKeyId)->sharedLock()->exists()
            ? $context->translationKeyId
            : null;

        return AiUsageRecord::query()->create([
            'team_id' => $teamId,
            'project_id' => $projectId,
            'translation_key_id' => $translationKeyId,
            'language_code' => $context->languageCode,
            'feature' => $context->feature,
            'provider' => $provider,
            'model' => $model,
            'processing_mode' => $processingMode,
            'credential_source' => $credentialSource,
            'status' => $status,
            'input_tokens' => $usage->inputTokens,
            'cached_input_tokens' => $usage->cachedInputTokens,
            'output_tokens' => $usage->outputTokens,
            'reasoning_tokens' => $usage->reasoningTokens,
            'list_price_usd_micros' => $listPrice,
            'provider_cost_usd_micros' => $providerCost,
            'billed_usd_micros' => $billed,
            'provider_request_id' => AiUsageFieldFilter::providerRequestId($providerRequestId),
            'error_code' => AiUsageFieldFilter::errorCode($errorCode),
            'duration_ms' => $durationMs,
        ]);
    }
}
