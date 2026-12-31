<?php

namespace App\Modules\Translations\Services;

use App\Modules\AiCredentials\Exceptions\ProviderKeyInOutputException;
use App\Modules\AiCredentials\Support\SecretRedactor;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\Translations\Data\AiTranslationQuestion;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\ExportProjectLanguageToCdnJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQuestion;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Stores an AI translation, for results of standard and batch requests alike.
 */
class AiTranslationResultWriter
{
    public function __construct(private TranslationValueRepository $translationValueRepository) {}

    /**
     * Fails with a version conflict when someone saved the target language since
     * $expectedVersion was read, so a person's edit is never overwritten. A result
     * that contains a provider key this process used is refused: translations are
     * shown to every member and exported. So is one that would replace a translation on
     * the strength of an answer that was undone meanwhile.
     */
    public function write(TranslationKey $translationKey, string $targetLanguage, string $translatedValue, int $expectedVersion, ?int $sourceValueId = null, ?int $answeredQuestionId = null): void
    {
        if (app(SecretRedactor::class)->containsKnownSecret($translatedValue)) {
            throw new ProviderKeyInOutputException("translation of key [{$translationKey->id}] into [{$targetLanguage}]");
        }

        DB::transaction(function () use ($translationKey, $targetLanguage, $translatedValue, $expectedVersion, $sourceValueId, $answeredQuestionId): void {
            // Locked before the value, in the order undoing an answer locks them.
            $answerStatus = $answeredQuestionId === null ? null : TranslationQuestion::query()->whereKey($answeredQuestionId)->sharedLock()->first()?->status;

            if ($expectedVersion !== 0 && $answerStatus === TranslationQuestionStatus::Undone) {
                throw new ConflictHttpException('The answer this translation was made with was undone.');
            }

            $this->translationValueRepository->createNextVersions(
                $translationKey,
                [
                    [
                        'language_code' => $targetLanguage,
                        // A missing target must conflict even with a concurrent version-zero import.
                        'expected_version' => $expectedVersion === 0 ? null : $expectedVersion,
                        'value' => $translatedValue,
                        'reasoning' => null,
                        'source_value_id' => $sourceValueId,
                        'answered_question_id' => $answeredQuestionId,
                    ],
                ],
                true,
            );

            ExportProjectLanguageToCdnJob::schedule($translationKey->project_id, $targetLanguage);
        });
    }

    /**
     * Releases the key's dispatch reservation and translates it again when its source
     * value changed after the prompt was built. Otherwise stores the question the model
     * asked with the translation, if any.
     */
    public function finish(
        TranslationKey $translationKey,
        string $targetLanguage,
        string $sourceLanguage,
        ?int $sourceValueId,
        ?string $sourceContextHash,
        AiProcessingMode $processingMode,
        ?TranslationDispatchLockService $translationDispatchLockService,
        ?AiTranslationQuestion $question = null,
    ): void {
        $translationDispatchLockService?->release($translationKey->id, $targetLanguage);
        $currentSourceValueId = $this->translationValueRepository->getLatestValuesForKey($translationKey)->get($sourceLanguage)?->id;
        $currentKey = $translationKey->fresh();

        if ($currentKey === null) {
            return;
        }

        if ($currentSourceValueId === $sourceValueId) {
            if ($question !== null && $sourceValueId !== null) {
                $this->recordQuestion($currentKey, $targetLanguage, $sourceValueId, $question);
            }

            return;
        }

        if ($translationDispatchLockService === null || $translationDispatchLockService->reserve($translationKey->id, $targetLanguage)) {
            (new BatchTranslateTranslationKeysJob([$translationKey->id], $targetLanguage, $sourceLanguage, processingMode: $processingMode))
                ->dispatchTracked([$currentKey->project_id]);
        }
    }

    /**
     * Questions are optional: one that holds a provider key or cannot be stored is
     * dropped, and the translation it came with stays.
     */
    private function recordQuestion(TranslationKey $translationKey, string $targetLanguage, int $sourceValueId, AiTranslationQuestion $question): void
    {
        if (app(SecretRedactor::class)->containsKnownSecret(implode("\n", [$question->term, $question->text, ...$question->answers]))) {
            return;
        }

        rescue(fn () => app(TranslationQuestionService::class)->record($translationKey, $targetLanguage, $sourceValueId, $question));
    }

    public static function contextHash(?string $context): ?string
    {
        return $context === null ? null : sha1($context);
    }
}
