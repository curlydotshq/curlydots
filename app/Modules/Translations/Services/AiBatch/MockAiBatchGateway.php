<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\Translations\Data\AiTranslationQuestion;
use App\Modules\Translations\Services\MockAiTranslator;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Batch API stand-in for mock mode. A batch finishes after
 * external_services.ai_translation.mock_batch_seconds (0 = on the first poll), and a
 * cancelled one returns no results, so the fallback can be tried locally.
 */
class MockAiBatchGateway implements AiBatchGateway
{
    public function __construct(private MockAiTranslator $translator) {}

    public function submit(AiProviderCredentials $credentials, array $requests, string $submissionToken): string
    {
        $batchId = 'mock_batch_'.Str::uuid();
        $prompts = [];
        foreach ($requests as $customId => $request) {
            $prompts[$customId] = $request->prompt();
        }

        Cache::put($this->cacheKey($batchId), [
            'ready_at' => now()->getTimestamp() + (int) config('external_services.ai_translation.mock_batch_seconds', 0),
            'cancelled' => false,
            'prompts' => $prompts,
        ], now()->addDays(2));
        Cache::put($this->cacheKey('token:'.$submissionToken), $batchId, now()->addDays(2));

        return $batchId;
    }

    public function findSubmitted(AiProviderCredentials $credentials, string $submissionToken, CarbonInterface $since, array $customIds): ?string
    {
        $batchId = Cache::get($this->cacheKey('token:'.$submissionToken));

        return is_string($batchId) ? $batchId : null;
    }

    public function state(AiProviderCredentials $credentials, string $batchId): AiBatchState
    {
        $batch = $this->batch($batchId);

        return $batch === null || $batch['cancelled'] || now()->getTimestamp() >= $batch['ready_at']
            ? AiBatchState::Ended
            : AiBatchState::InProgress;
    }

    public function cancel(AiProviderCredentials $credentials, string $batchId): void
    {
        $batch = $this->batch($batchId);

        if ($batch !== null && now()->getTimestamp() < $batch['ready_at']) {
            Cache::put($this->cacheKey($batchId), [...$batch, 'cancelled' => true], now()->addDays(2));
        }
    }

    public function results(AiProviderCredentials $credentials, string $batchId): array
    {
        $batch = $this->batch($batchId);

        if ($batch === null || $batch['cancelled']) {
            return [];
        }

        $results = [];
        foreach ($batch['prompts'] as $customId => $prompt) {
            if ($this->translator->isBatchPrompt($prompt)) {
                $batchResult = $this->translator->translateBatch($prompt);
                $parsed = [];
                foreach ($batchResult['translations'] as $entry) {
                    $parsed[(int) $entry['id']] = [
                        'translated_value' => $entry['translated_value'],
                        'question' => AiTranslationQuestion::fromPayload($entry['question'] ?? null),
                    ];
                }
                $results[$customId] = new AiBatchItemResult(null, $batchResult['usage'], 'mock_'.$customId, batchTranslations: $parsed);

                continue;
            }

            $translation = $this->translator->translate($prompt);
            $results[$customId] = new AiBatchItemResult($translation['translated_value'], $translation['usage'], 'mock_'.$customId, question: AiTranslationQuestion::fromPayload($translation['question'] ?? null));
        }

        return $results;
    }

    public function discard(AiProviderCredentials $credentials, string $batchId): void
    {
        Cache::forget($this->cacheKey($batchId));
    }

    /**
     * @return array{ready_at: int, cancelled: bool, prompts: array<string, string>}|null
     */
    private function batch(string $batchId): ?array
    {
        /** @var array{ready_at: int, cancelled: bool, prompts: array<string, string>}|null */
        return Cache::get($this->cacheKey($batchId));
    }

    private function cacheKey(string $batchId): string
    {
        return 'ai-translation-mock-batch:'.$batchId;
    }
}
