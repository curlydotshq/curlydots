<?php

namespace App\Modules\Translations\Services;

use App\Modules\Translations\Models\AiTranslationTruncation;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Repositories\TranslationValueRepository;

/**
 * Ends the loop of translations that never fit into the model's own output limit. The first
 * attempt may also ask a question, the second one only translates, and after that the
 * text waits until its source, context, answer or the configured model changes.
 */
class TranslationTruncationService
{
    public const MAX_ATTEMPTS = 2;

    public function __construct(
        private TranslationValueRepository $translationValueRepository,
        private TranslationQuestionService $translationQuestionService,
    ) {}

    public function attempts(int $translationKeyId, string $language, ?int $sourceValueId, ?string $contextHash, ?int $answeredQuestionId): int
    {
        return (int) AiTranslationTruncation::query()
            ->where('translation_key_id', $translationKeyId)
            ->where('language_code', $language)
            ->where('request_hash', $this->requestHash($sourceValueId, $contextHash, $answeredQuestionId))
            ->value('attempts');
    }

    public function record(int $translationKeyId, string $language, ?int $sourceValueId, ?string $contextHash, ?int $answeredQuestionId): void
    {
        $attempts = $this->attempts($translationKeyId, $language, $sourceValueId, $contextHash, $answeredQuestionId) + 1;

        AiTranslationTruncation::query()->updateOrCreate(
            ['translation_key_id' => $translationKeyId, 'language_code' => $language],
            ['request_hash' => $this->requestHash($sourceValueId, $contextHash, $answeredQuestionId), 'attempts' => min($attempts, self::MAX_ATTEMPTS)],
        );
    }

    /**
     * Leaves out keys that would only be cut off again, so a sweep starts no work for them.
     *
     * @param  list<int>  $translationKeyIds
     * @return list<int>
     */
    public function withoutExhausted(array $translationKeyIds, string $language, string $sourceLanguage): array
    {
        $exhausted = [];
        $cutOffKeyIds = AiTranslationTruncation::query()
            ->whereIn('translation_key_id', $translationKeyIds)
            ->where('language_code', $language)
            ->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->pluck('translation_key_id');

        foreach (TranslationKey::query()->whereKey($cutOffKeyIds)->get() as $translationKey) {
            $attempts = $this->attempts(
                $translationKey->id,
                $language,
                $this->translationValueRepository->getLatestValuesForKey($translationKey)->get($sourceLanguage)?->id,
                AiTranslationResultWriter::contextHash($translationKey->context),
                $this->translationQuestionService->answerFor($translationKey)?->translation_question_id,
            );

            if ($attempts >= self::MAX_ATTEMPTS) {
                $exhausted[] = $translationKey->id;
            }
        }

        return array_values(array_diff($translationKeyIds, $exhausted));
    }

    private function requestHash(?int $sourceValueId, ?string $contextHash, ?int $answeredQuestionId): string
    {
        return sha1(json_encode([
            $sourceValueId, $contextHash, $answeredQuestionId, config('ai_translation.models'),
        ], JSON_THROW_ON_ERROR));
    }
}
