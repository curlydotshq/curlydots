<?php

namespace App\Modules\AiUsage\Services;

use App\Modules\AiUsage\Data\AiTokenUsage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The providers' published standard prices from config/ai_usage.php, in USD per 1M
 * tokens, without batch or other discounts. A model has one price set, or a list of
 * sets with a "from" date (UTC) when the provider announced a price change; a request
 * is priced with the set in effect when it was sent.
 */
class AiPriceList
{
    /**
     * USD per 1M tokens times tokens is micro-USD, so no unit conversion is needed.
     */
    public function listPriceUsdMicros(string $provider, string $model, AiTokenUsage $usage, CarbonInterface $requestedAt): ?int
    {
        $prices = $this->pricesFor($provider, $model, $requestedAt);

        if ($prices === null) {
            return null;
        }

        $inputPrice = (float) ($prices['input'] ?? 0);
        $uncachedInput = max(0, $usage->inputTokens - $usage->cachedInputTokens - $usage->cacheWriteInputTokens);

        return (int) round(
            $uncachedInput * $inputPrice
            + $usage->cachedInputTokens * (float) ($prices['cached_input'] ?? $inputPrice)
            + $usage->cacheWriteInputTokens * (float) ($prices['cache_write'] ?? $inputPrice)
            + $usage->outputTokens * (float) ($prices['output'] ?? 0),
        );
    }

    public function hasPrice(string $provider, string $model, CarbonInterface $requestedAt): bool
    {
        return $this->pricesFor($provider, $model, $requestedAt) !== null;
    }

    /**
     * Model names contain dots, so they are looked up by array key, not config dot notation.
     *
     * @return array<string, mixed>|null
     */
    private function pricesFor(string $provider, string $model, CarbonInterface $requestedAt): ?array
    {
        $providerPrices = config('ai_usage.prices.'.$provider);
        $modelPrices = is_array($providerPrices) ? ($providerPrices[$model] ?? null) : null;

        if (! is_array($modelPrices)) {
            return null;
        }

        if (! array_is_list($modelPrices)) {
            return $modelPrices;
        }

        $inEffect = null;
        foreach ($modelPrices as $priceSet) {
            $from = CarbonImmutable::parse((string) ($priceSet['from'] ?? '1970-01-01'), 'UTC');

            if ($from->lte($requestedAt) && ($inEffect === null || $from->gte(CarbonImmutable::parse((string) $inEffect['from'], 'UTC')))) {
                $inEffect = $priceSet;
            }
        }

        return $inEffect;
    }
}
