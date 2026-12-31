<?php

namespace App\Modules\Translations\Services;

use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Exceptions\UnpricedPlatformModelException;
use App\Modules\AiUsage\Services\AiPriceList;
use Illuminate\Support\Facades\Cache;

/**
 * On the hosted version (billing.enabled), work paid with the platform's key needs
 * a price for the model it is sent with, because it would otherwise be billed
 * nothing. Ask right before every provider request, with the credentials that
 * request uses: credentials resolved earlier may since have turned into the
 * platform's, for example when a team removed its own key. Team keys and
 * self-hosted installations are always allowed.
 */
class AiTranslationPriceGuard
{
    public function __construct(
        private AiTranslationRequestFactory $requests,
        private AiPriceList $prices,
        private AiTranslationBlockNotice $blockNotice,
    ) {}

    /**
     * False when the request must not be sent. The gap is then reported at most once
     * an hour per model, and the team (when known) sees why on its dashboard.
     */
    public function allows(AiProviderCredentials $credentials, ?int $teamId): bool
    {
        if ($credentials->source !== AiCredentialSource::Platform || ! config('billing.enabled')) {
            return true;
        }

        $model = $this->requests->model($credentials);

        if ($this->prices->hasPrice($credentials->provider, $model, now())) {
            return true;
        }

        if (Cache::add("ai-usage:unpriced-platform-model-reported:{$credentials->provider}:{$model}", true, 3600)) {
            report(new UnpricedPlatformModelException($credentials->provider, $model));
        }

        if ($teamId !== null) {
            $this->blockNotice->block($teamId, AiTranslationBlockNotice::MODEL_NOT_PRICED);
        }

        return false;
    }

    /**
     * @throws UnpricedPlatformModelException when allows() refuses the request
     */
    public function ensurePriced(AiProviderCredentials $credentials, ?int $teamId): void
    {
        if (! $this->allows($credentials, $teamId)) {
            throw new UnpricedPlatformModelException($credentials->provider, $this->requests->model($credentials));
        }
    }
}
