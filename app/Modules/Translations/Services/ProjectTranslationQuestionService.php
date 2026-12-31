<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Data\TranslationQuestionData;
use App\Modules\Translations\Data\TranslationQuestionKeyData;
use App\Modules\Translations\Data\TranslationQuestionTranslationData;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Jobs\ExportProjectLanguageToCdnJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQuestion;
use App\Modules\Translations\Models\TranslationQuestionKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Shows a project's questions to people and coding agents and takes their answers.
 */
class ProjectTranslationQuestionService
{
    public const PER_PAGE = 20;

    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private TranslationQuestionService $questions,
        private ProjectSettingsService $settings,
        private TranslationValueRepository $values,
    ) {}

    /** @return array<string, list<string>> */
    public static function answerRules(): array
    {
        return [
            'answer' => ['required', 'string', 'max:500'],
            'key_ids' => ['required', 'array', 'list'],
            'key_ids.*' => ['required', 'uuid'],
            'excluded_key_ids' => ['sometimes', 'array', 'list'],
            'excluded_key_ids.*' => ['required', 'uuid'],
        ];
    }

    public function openCount(Project $project): int
    {
        try {
            return $this->visibleQuestions($project, $this->settings->getForProject($project))->count();
        } catch (UnprocessableEntityHttpException) {
            return 0;
        }
    }

    /**
     * Open questions come with the most keys first, answered and dismissed ones with the
     * newest first. Dismissed ones are left out once reopening them would show nothing.
     *
     * @return LengthAwarePaginator<int, TranslationQuestionData>
     */
    public function list(Project $project, TranslationQuestionStatus $status, ?int $page = null): LengthAwarePaginator
    {
        try {
            $settings = $this->settings->getForProject($project);
        } catch (UnprocessableEntityHttpException) {
            return new LengthAwarePaginator([], 0, self::PER_PAGE);
        }

        $query = match ($status) {
            TranslationQuestionStatus::Open => $this->visibleQuestions($project, $settings)
                ->withCount(['keys as active_keys_count' => fn (Builder $keys) => $this->questions->whereActive($keys, $settings)])
                ->orderByDesc('active_keys_count')
                ->orderBy('id'),
            TranslationQuestionStatus::Dismissed => $this->visibleQuestions($project, $settings, $status)
                ->orderByDesc('updated_at')
                ->orderByDesc('id'),
            default => TranslationQuestion::query()
                ->where('project_id', $project->id)
                ->where('status', $status)
                ->orderByDesc('answered_at')
                ->orderByDesc('id'),
        };
        $questions = $query->paginate(self::PER_PAGE, page: $page);

        return new LengthAwarePaginator(
            $this->present($questions->getCollection(), $settings),
            $questions->total(),
            self::PER_PAGE,
            $questions->currentPage(),
        );
    }

    /**
     * The answer applies to $keyIds. Their AI translations are outdated from now on;
     * AutotranslateProjectJob renews them. Keys merged into the question since it was
     * read are in neither list: the answer is refused, because nobody checked them.
     *
     * @param  list<string>  $keyIds  public IDs of translation keys the answer fits
     * @param  list<string>  $excludedKeyIds  public IDs of translation keys it does not fit
     */
    public function answer(Project $project, string $questionId, string $answer, array $keyIds, array $excludedKeyIds, User $user, string $via): TranslationQuestionData
    {
        $settings = $this->settings->getForProject($project);

        return DB::transaction(function () use ($project, $questionId, $answer, $keyIds, $excludedKeyIds, $user, $via, $settings): TranslationQuestionData {
            $question = $this->lockOpen($project, $questionId);
            $active = $question->keys()->with('translationKey')
                ->where(fn (Builder $keys) => $this->questions->whereActive($keys, $settings))
                ->get();
            $activeIds = $active->map(static fn (TranslationQuestionKey $key): string => $key->translationKey->public_id)->all();

            if (array_diff($activeIds, $keyIds, $excludedKeyIds) !== []) {
                throw new ConflictHttpException('This question now covers more texts. Check them and answer again.');
            }

            $covered = $active->filter(static fn (TranslationQuestionKey $key): bool => in_array($key->translationKey->public_id, array_diff($keyIds, $excludedKeyIds), true));

            if ($covered->isEmpty()) {
                throw ValidationException::withMessages(['key_ids' => 'Keep at least one key, or dismiss the question.']);
            }

            $question->keys()->whereKeyNot($covered->modelKeys())->update(['is_excluded' => true]);
            $question->update([
                'status' => TranslationQuestionStatus::Answered,
                'answer' => Str::squish($answer),
                'answered_via' => $via,
                'answered_by_user_id' => $user->id,
                'answered_at' => now(),
            ]);

            return $this->present(collect([$question]), $settings)[0];
        }, self::DEADLOCK_ATTEMPTS);
    }

    public function dismiss(Project $project, string $questionId): TranslationQuestionData
    {
        $settings = $this->settings->getForProject($project);

        return DB::transaction(function () use ($project, $questionId, $settings): TranslationQuestionData {
            $question = $this->lockOpen($project, $questionId);
            $question->update(['status' => TranslationQuestionStatus::Dismissed]);

            return $this->present(collect([$question]), $settings)[0];
        });
    }

    /**
     * Takes an answer back. Its keys move to a new open question, and AI translations the
     * answer changed get their earlier text back as a new version, without an AI request.
     * AI texts that have no earlier version for the same source text are translated again
     * by AutotranslateProjectJob. Texts a person changed since stay. A coding
     * agent can only undo answers given through MCP, never a person's.
     *
     * A person can also undo a dismissal, which only opens the question again.
     *
     * @return TranslationQuestionData the question, open again; an answered one gets a new ID
     */
    public function undo(Project $project, string $questionId, User $user, string $via): TranslationQuestionData
    {
        $settings = $this->settings->getForProject($project);

        return DB::transaction(function () use ($project, $questionId, $user, $via, $settings): TranslationQuestionData {
            $answered = $this->lock($project, $questionId);

            if ($answered->status === TranslationQuestionStatus::Dismissed && $via !== 'mcp') {
                $answered->update(['status' => TranslationQuestionStatus::Open]);

                return $this->present(collect([$answered]), $settings)[0];
            }

            if ($answered->status !== TranslationQuestionStatus::Answered) {
                throw new ConflictHttpException('Only an answered question can be undone.');
            }

            if ($via === 'mcp' && $answered->answered_via !== 'mcp') {
                throw new ConflictHttpException('A person gave this answer. Only a person can undo it, on the Questions page.');
            }

            $covered = $answered->keys()->where('is_excluded', false)->with('translationKey')->get();
            $question = TranslationQuestion::query()->create([
                ...$answered->only(['project_id', 'term', 'question', 'suggested_answers']),
                'status' => TranslationQuestionStatus::Open,
                'grouped_at' => now(),
            ]);
            $answered->keys()->update(['translation_question_id' => $question->id, 'is_excluded' => false]);
            $answered->update([
                'status' => TranslationQuestionStatus::Undone,
                'undone_via' => $via,
                'undone_by_user_id' => $user->id,
                'undone_at' => now(),
            ]);

            foreach ($covered as $key) {
                $this->restore($key->translationKey, $answered->id);
            }

            return $this->present(collect([$question]), $settings)[0];
        }, self::DEADLOCK_ATTEMPTS);
    }

    private function restore(TranslationKey $translationKey, int $questionId): void
    {
        foreach ($this->values->getValuesForKeyGroupedByLanguage($translationKey) as $language => $history) {
            $current = $history->firstOrFail();
            $change = $this->change($history, $questionId);

            if ($change === null || $change['after']->id !== $current->id) {
                continue;
            }

            try {
                $this->values->createNextVersions($translationKey, [[
                    'language_code' => $language,
                    'expected_version' => $current->version,
                    'value' => $change['before']->translation_value,
                    'source_value_id' => $change['before']->source_value_id ?? $change['after']->source_value_id,
                    'answered_question_id' => $change['before']->answered_question_id,
                    'created_with_question_id' => $change['before']->created_with_question_id,
                ]], true);

                ExportProjectLanguageToCdnJob::schedule($translationKey->project_id, $language);
            } catch (ConflictHttpException) {
                // Someone saved this translation just now; their text stays.
            }
        }
    }

    /**
     * What an answer changed in one language: the first version made with it and the one
     * before, unless that one was already confirmed by the answer or belongs to another
     * source text. A version without a source was saved before sources were tracked, and
     * its source text has not changed since. Later versions are not the answer's doing.
     *
     * @param  Collection<int, TranslationValue>  $history  newest first
     * @return array{before: TranslationValue, after: TranslationValue}|null
     */
    private function change(Collection $history, int $questionId): ?array
    {
        $index = $history->keys()->last(static fn (int $index): bool => $history[$index]->created_with_question_id === $questionId);
        $after = $index === null ? null : $history->get($index);
        $before = $index === null ? null : $history->get($index + 1);

        return $after === null || $before === null || $before->answered_question_id === $questionId || ($before->source_value_id ?? $after->source_value_id) !== $after->source_value_id
            ? null
            : ['before' => $before, 'after' => $after];
    }

    private function lock(Project $project, string $questionId): TranslationQuestion
    {
        return TranslationQuestion::query()
            ->where('project_id', $project->id)
            ->where('public_id', $questionId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function lockOpen(Project $project, string $questionId): TranslationQuestion
    {
        $question = $this->lock($project, $questionId);

        if ($question->status !== TranslationQuestionStatus::Open) {
            throw new ConflictHttpException('This question was already answered or dismissed.');
        }

        return $question;
    }

    /**
     * @return Builder<TranslationQuestion>
     */
    private function visibleQuestions(Project $project, ProjectSettingsData $settings, TranslationQuestionStatus $status = TranslationQuestionStatus::Open): Builder
    {
        return $this->questions->openQuestions($project->id, $settings, $status)->whereNotNull('grouped_at');
    }

    /**
     * @param  Collection<int, TranslationQuestion>  $questions
     * @return list<TranslationQuestionData>
     */
    private function present(Collection $questions, ProjectSettingsData $settings): array
    {
        $keys = TranslationQuestionKey::query()
            ->whereIn('translation_question_id', $questions->pluck('id'))
            ->where('is_excluded', false)
            ->where(fn (Builder $query) => $query
                ->whereHas('question', fn (Builder $question) => $question->where('status', TranslationQuestionStatus::Answered))
                ->orWhere(fn (Builder $active) => $this->questions->whereActive($active, $settings)))
            ->with(['translationKey', 'sourceValue'])
            ->orderBy('id')
            ->get();
        /** @var list<int> $translationKeyIds */
        $translationKeyIds = $keys->pluck('translation_key_id')->unique()->values()->all();
        $newestAnswerIds = $this->questions->newestAnswerIds($translationKeyIds);
        $targetLanguages = array_values(array_diff($settings->translated_languages, [$settings->default_language]));
        $versions = TranslationValue::query()
            ->whereIn('translation_key_id', $translationKeyIds)
            ->whereIn('language_code', $targetLanguages)
            ->when($questions->every(static fn (TranslationQuestion $question): bool => $question->status === TranslationQuestionStatus::Open), fn (Builder $values) => $values
                ->whereNotExists($this->questions->newerValue(...)))
            ->orderByDesc('version')
            ->get(['id', 'translation_key_id', 'language_code', 'version', 'translation_value', 'is_ai_translation', 'source_value_id', 'answered_question_id', 'created_with_question_id'])
            ->groupBy(static fn (TranslationValue $value): string => $value->translation_key_id.':'.$value->language_code);
        $keysByQuestion = $keys->groupBy('translation_question_id');
        $users = User::query()->whereKey($questions->pluck('answered_by_user_id')->filter())->pluck('name', 'id');

        return array_values($questions->map(function (TranslationQuestion $question) use ($keysByQuestion, $versions, $targetLanguages, $newestAnswerIds, $users): TranslationQuestionData {
            $keptLanguages = [];
            $affected = 0;
            $keyData = [];

            foreach ($keysByQuestion->get($question->id, collect()) as $key) {
                $translations = [];

                foreach ($targetLanguages as $language) {
                    $history = $versions->get($key->translation_key_id.':'.$language);

                    if ($history === null) {
                        continue;
                    }

                    if ($history->firstOrFail()->is_ai_translation) {
                        $affected++;
                    } else {
                        $keptLanguages[$language] = true;
                    }

                    $translations[] = $this->translation($question, $history, $newestAnswerIds[$key->translation_key_id] ?? null);
                }

                $keyData[] = new TranslationQuestionKeyData(
                    id: $key->translationKey->public_id,
                    key: $key->translationKey->key,
                    source_value: (string) $key->sourceValue->translation_value,
                    context: $key->translationKey->context,
                    translations: $translations,
                );
            }

            return new TranslationQuestionData(
                id: $question->public_id,
                term: $question->term,
                question: $question->question,
                suggested_answers: $question->suggested_answers,
                status: $question->status->value,
                answer: $question->answer,
                answered_by: $users->get($question->answered_by_user_id),
                answered_via: $question->answered_via,
                answered_at: $question->answered_at?->toIso8601String(),
                keys: $keyData,
                kept_languages: array_keys($keptLanguages),
                affected_translations: $affected,
            );
        })->all());
    }

    /**
     * @param  Collection<int, TranslationValue>  $history  newest first, never empty
     */
    private function translation(TranslationQuestion $question, Collection $history, ?int $newestAnswerId): TranslationQuestionTranslationData
    {
        $current = $history->firstOrFail();
        $change = $this->change($history, $question->id);
        $effect = match (true) {
            $question->status !== TranslationQuestionStatus::Answered => null,
            $change !== null => 'changed',
            ! $current->is_ai_translation => 'kept',
            $newestAnswerId === $question->id && $current->answered_question_id !== $question->id => 'pending',
            $history->contains('answered_question_id', $question->id) => 'unchanged',
            default => 'superseded',
        };

        return new TranslationQuestionTranslationData(
            language_code: $current->language_code,
            value: (string) $current->translation_value,
            is_ai_translation: (bool) $current->is_ai_translation,
            effect: $effect,
            previous_value: $change === null ? null : (string) $change['before']->translation_value,
            answer_value: $change === null ? null : (string) $change['after']->translation_value,
        );
    }
}
