<?php

namespace App\Modules\Translations\Services;

use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Translations\Data\AiTranslationQuestion;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQuestion;
use App\Modules\Translations\Models\TranslationQuestionKey;
use App\Modules\Translations\Models\TranslationRepair;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Connects the translation pipeline with the questions the model asks: stores new
 * questions, supplies answers for prompts and finds translations an answer outdated.
 */
class TranslationQuestionService
{
    private const MAX_HINTS = 5;

    /** Bounds the lookup of related answers: words of a text, and words of a term. */
    private const MAX_WORDS = 200;

    private const MAX_TERM_WORDS = 5;

    /** People check every key a question covers, and each one is listed with it. */
    private const MAX_KEYS_PER_QUESTION = 100;

    /** Questions wait for running translations at most this long before they are compared. */
    private const MAX_GROUPING_DELAY_HOURS = 6;

    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(private TranslationValueRepository $translationValueRepository) {}

    /**
     * Stores a question once per key and source text. Another language asking about the
     * same text joins the open question; an answered one is not asked again. One that
     * was dismissed, or whose answer excluded this key, may come back.
     */
    public function record(TranslationKey $translationKey, string $targetLanguage, int $sourceValueId, AiTranslationQuestion $asked): void
    {
        try {
            $this->store($translationKey, $targetLanguage, $sourceValueId, $asked);
        } catch (UniqueConstraintViolationException) {
            // Another language stored its question for this text first; join that one.
            $this->store($translationKey, $targetLanguage, $sourceValueId, $asked);
        }
    }

    private function store(TranslationKey $translationKey, string $targetLanguage, int $sourceValueId, AiTranslationQuestion $asked): void
    {
        DB::transaction(function () use ($translationKey, $targetLanguage, $sourceValueId, $asked): void {
            // Languages asking about one text take turns on its row, which saving a new source
            // text locks first too. Locking a question row that does not exist yet would lock a
            // gap instead, on which MySQL lets them deadlock. The question is locked before its
            // keys, as answering, merging and undoing do.
            TranslationValue::query()->whereKey($sourceValueId)->lockForUpdate()->value('id');
            $coverage = TranslationQuestionKey::query()
                ->where('translation_key_id', $translationKey->id)
                ->where('source_value_id', $sourceValueId);
            $questionId = $coverage->clone()->value('translation_question_id');
            $previous = $questionId === null ? null : TranslationQuestion::query()->whereKey($questionId)->sharedLock()->first();
            $covered = $questionId === null ? null : $coverage->lockForUpdate()->first();

            if ($covered !== null && $covered->translation_question_id !== $questionId) {
                // A merge or undo moved the key before the locks were taken.
                $previous = $covered->question()->sharedLock()->first();
            }

            if ($covered !== null && $previous?->status === TranslationQuestionStatus::Open) {
                $covered->update([
                    'language_codes' => array_values(array_unique([...$covered->language_codes, $targetLanguage])),
                    'top_likelihood' => min($covered->top_likelihood, $asked->topLikelihood),
                ]);

                return;
            }

            if ($covered !== null && ! $covered->is_excluded && $previous?->status === TranslationQuestionStatus::Answered) {
                return;
            }

            $question = TranslationQuestion::query()->create([
                'project_id' => $translationKey->project_id,
                'term' => $asked->term,
                'question' => $asked->text,
                'suggested_answers' => $asked->answers,
                'status' => TranslationQuestionStatus::Open,
            ]);

            ($covered ?? new TranslationQuestionKey(['translation_key_id' => $translationKey->id, 'source_value_id' => $sourceValueId]))
                ->fill([
                    'translation_question_id' => $question->id,
                    'language_codes' => [$targetLanguage],
                    'top_likelihood' => $asked->topLikelihood,
                    'is_excluded' => false,
                ])->save();

            if ($previous?->status === TranslationQuestionStatus::Dismissed && ! $previous->keys()->exists()) {
                $previous->delete();
            }
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The newest answer that applies to the key, also when its source text changed since.
     */
    public function answerFor(TranslationKey $translationKey): ?TranslationQuestionKey
    {
        return $this->latestAnswers(fn (Builder $query) => $query->where('translation_key_id', $translationKey->id))->first();
    }

    /**
     * Answers given for other keys whose unclear term also appears in this text, those
     * people gave themselves before those of coding agents. Looks the text's words up by
     * hash, so the cost does not grow with the number of answers.
     *
     * @return list<TranslationQuestion>
     */
    public function relatedAnswers(TranslationKey $translationKey, string $sourceText): array
    {
        return array_values(TranslationQuestion::query()
            ->where('project_id', $translationKey->project_id)
            ->where('status', TranslationQuestionStatus::Answered)
            ->whereIn('term_hash', self::phraseHashes($sourceText))
            ->whereDoesntHave('keys', fn (Builder $query) => $query->where('translation_key_id', $translationKey->id))
            ->orderByRaw("answered_via = 'mcp'")
            ->orderByDesc('answered_at')
            ->orderByDesc('id')
            ->limit(self::MAX_HINTS)
            ->get()
            ->all());
    }

    public static function termHash(string $term): string
    {
        return sha1(implode(' ', self::words($term)));
    }

    /**
     * The term hashes of every phrase in the text that could be a term.
     *
     * @return list<string>
     */
    private static function phraseHashes(string $text): array
    {
        $words = array_slice(self::words($text), 0, self::MAX_WORDS);
        $hashes = [];

        foreach (array_keys($words) as $start) {
            for ($length = 1; $length <= min(self::MAX_TERM_WORDS, count($words) - $start); $length++) {
                $hashes[sha1(implode(' ', array_slice($words, $start, $length)))] = true;
            }
        }

        return array_map(strval(...), array_keys($hashes));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}\p{M}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Whether the project's new questions can be compared now: its translations are
     * finished, so one request covers all their questions, or the oldest one waited long
     * enough. Provider batches count too; the tracker forgets those that take long.
     */
    public function readyToGroup(int $projectId, ProjectSettingsData $settings): bool
    {
        $oldest = $this->openQuestions($projectId, $settings)->whereNull('grouped_at')->min('created_at');

        if ($oldest === null) {
            return false;
        }

        if (Carbon::parse($oldest)->lte(now()->subHours(self::MAX_GROUPING_DELAY_HOURS))) {
            return true;
        }

        return app(ActiveTranslationTracker::class)->activeLanguages([$projectId => $settings->translated_languages]) === []
            && ! TranslationRepair::query()->where('project_id', $projectId)->exists()
            && ! AiTranslationBatch::query()
                ->whereIn('status', [AiTranslationBatchStatus::Submitted, AiTranslationBatchStatus::Unconfirmed])
                ->whereHas('items', fn (Builder $items) => $items
                    ->where('status', AiTranslationBatchItemStatus::Pending)
                    ->whereRelation('translationKey', 'project_id', $projectId))
                ->exists();
    }

    /**
     * Current AI translations that were made without the newest answer for their key, or
     * with an answer that was undone. Translations people wrote are never outdated.
     *
     * @param  list<string>  $targetLanguages
     * @return array<string, list<int>> key IDs by target language
     */
    public function outdatedKeyIds(int $projectId, array $targetLanguages): array
    {
        $answers = $this->latestAnswers(fn (Builder $query) => $query->whereRelation('translationKey', 'project_id', $projectId));
        $outdated = [];

        foreach ($answers->keys()->chunk(500) as $keyIds) {
            foreach ($targetLanguages as $language) {
                foreach ($this->translationValueRepository->getLatestValuesForKeysByLanguage(array_values($keyIds->all()), $language) as $keyId => $value) {
                    if ($this->isOutdated($value, $answers[$keyId]->translation_question_id)) {
                        $outdated[$language][] = (int) $keyId;
                    }
                }
            }
        }

        $undoneIds = TranslationQuestion::query()->where('project_id', $projectId)->where('status', TranslationQuestionStatus::Undone)->pluck('id');

        if ($undoneIds->isNotEmpty()) {
            TranslationValue::query()
                ->whereRelation('translationKey', 'project_id', $projectId)
                ->whereIn('language_code', $targetLanguages)
                ->where('is_ai_translation', true)
                ->whereIn('answered_question_id', $undoneIds)
                ->whereColumn('created_with_question_id', 'answered_question_id')
                ->whereNotExists($this->newerValue(...))
                ->get(['translation_key_id', 'language_code'])
                ->reject(static fn (TranslationValue $value): bool => $answers->has($value->translation_key_id))
                ->each(function (TranslationValue $value) use (&$outdated): void {
                    $outdated[$value->language_code][] = $value->translation_key_id;
                });
        }

        return $outdated;
    }

    /**
     * Whether an AI translation needs renewal for $answeredQuestionId, the answer that
     * applies to its key now. Without one, only a text an undone answer created does; once
     * it is renewed or confirmed, it no longer names that answer.
     */
    public function isOutdated(TranslationValue $value, ?int $answeredQuestionId): bool
    {
        if (! $value->is_ai_translation || $value->answered_question_id === $answeredQuestionId) {
            return false;
        }

        return $answeredQuestionId !== null
            || ($value->created_with_question_id === $value->answered_question_id
                && TranslationQuestion::query()->whereKey($value->answered_question_id)->where('status', TranslationQuestionStatus::Undone)->exists());
    }

    /**
     * Open questions, or dismissed ones, worth showing: at least one key is active and the
     * model was unsure enough about it.
     *
     * @return Builder<TranslationQuestion>
     */
    public function openQuestions(int $projectId, ProjectSettingsData $settings, TranslationQuestionStatus $status = TranslationQuestionStatus::Open): Builder
    {
        return TranslationQuestion::query()
            ->where('project_id', $projectId)
            ->where('status', $status)
            ->whereHas('keys', function (Builder $query) use ($settings): void {
                $this->whereActive($query, $settings);
                $this->whereUnsure($query);
            });
    }

    /**
     * Limits question keys to those whose best guess was not likely enough.
     *
     * @param  Builder<TranslationQuestionKey>  $query
     */
    public function whereUnsure(Builder $query): void
    {
        $query->where('top_likelihood', '<=', (int) config('ai_translation.question_max_likelihood', 60));
    }

    /**
     * Limits question keys to those that still matter: the source text is unchanged and
     * at least one target language still has an AI translation.
     *
     * @param  Builder<TranslationQuestionKey>  $query
     */
    public function whereActive(Builder $query, ProjectSettingsData $settings): void
    {
        $query
            ->where('is_excluded', false)
            ->whereIn('source_value_id', TranslationValue::query()
                ->select('translation_values.id')
                ->where('language_code', $settings->default_language)
                ->whereColumn('translation_values.translation_key_id', 'translation_question_keys.translation_key_id')
                ->whereNotExists($this->newerValue(...)))
            ->whereExists(TranslationValue::query()
                ->select('translation_values.id')
                ->whereIn('language_code', array_values(array_diff($settings->translated_languages, [$settings->default_language])))
                ->where('is_ai_translation', true)
                ->whereColumn('translation_values.translation_key_id', 'translation_question_keys.translation_key_id')
                ->whereNotExists($this->newerValue(...)));
    }

    /**
     * Turns open questions about the same ambiguity into one that covers all their keys.
     * A question people already see is kept; one answered in the meantime is left out, and
     * so is one that would make the merged question cover too many keys to check.
     *
     * @param  list<int>  $questionIds
     * @param  list<string>  $answers
     */
    public function merge(array $questionIds, string $question, array $answers): void
    {
        DB::transaction(function () use ($questionIds, $question, $answers): void {
            $questions = TranslationQuestion::query()
                ->whereKey($questionIds)
                ->where('status', TranslationQuestionStatus::Open)
                ->withCount('keys')
                ->orderByRaw('grouped_at IS NULL')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $kept = $questions->shift();
            $covered = (int) $kept?->keys_count;
            $questions = $questions->filter(static function (TranslationQuestion $merged) use (&$covered): bool {
                $fits = $covered + $merged->keys_count <= self::MAX_KEYS_PER_QUESTION;
                $covered += $fits ? (int) $merged->keys_count : 0;

                return $fits;
            });

            if ($kept === null || $questions->isEmpty()) {
                return;
            }

            TranslationQuestionKey::query()
                ->whereIn('translation_question_id', $questions->pluck('id'))
                ->update(['translation_question_id' => $kept->id]);
            TranslationQuestion::query()->whereKey($questions->pluck('id'))->delete();
            $kept->update(['question' => $question, 'suggested_answers' => $answers]);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The question whose answer currently applies to each key.
     *
     * @param  list<int>  $translationKeyIds
     * @return array<int, int> question IDs by translation key ID
     */
    public function newestAnswerIds(array $translationKeyIds): array
    {
        /** @var array<int, int> */
        return $this->latestAnswers(fn (Builder $query) => $query->whereIn('translation_key_id', $translationKeyIds))
            ->map(static fn (TranslationQuestionKey $key): int => $key->translation_question_id)
            ->all();
    }

    public function newerValue(\Illuminate\Database\Query\Builder $query): void
    {
        $query->selectRaw('1')
            ->from('translation_values as newer')
            ->whereColumn('newer.translation_key_id', 'translation_values.translation_key_id')
            ->whereColumn('newer.language_code', 'translation_values.language_code')
            ->whereColumn('newer.version', '>', 'translation_values.version');
    }

    /**
     * @param  callable(Builder<TranslationQuestionKey>): mixed  $scope
     * @return Collection<int, TranslationQuestionKey> by translation key ID
     */
    private function latestAnswers(callable $scope): Collection
    {
        $query = TranslationQuestionKey::query()
            ->select('translation_question_keys.*')
            ->join('translation_questions', 'translation_questions.id', '=', 'translation_question_keys.translation_question_id')
            ->where('translation_questions.status', TranslationQuestionStatus::Answered)
            ->where('is_excluded', false)
            ->orderBy('translation_questions.answered_at')
            ->orderBy('translation_questions.id')
            ->with(['question', 'sourceValue']);
        $scope($query);

        /** @var Collection<int, TranslationQuestionKey> */
        return $query->get()->keyBy('translation_key_id');
    }
}
