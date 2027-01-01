<?php

namespace App\Modules\Translations\Repositories;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TranslationValueRepository
{
    public function __construct(
        private ?LanguageTokenService $languageTokenService = null,
    ) {
        $this->languageTokenService ??= app(LanguageTokenService::class);
    }

    /**
     * @return array<string, string>
     */
    public function getLatestValuesForProjectLanguage(Project $project, string $languageCode): array
    {
        return $this->getLatestTranslationsForProjectLanguage($project, $languageCode)
            ->map(static fn (TranslationValue $value): string => $value->translation_value)
            ->all();
    }

    /**
     * @return Collection<string, TranslationValue> Latest values by translation key.
     */
    public function getLatestTranslationsForProjectLanguage(Project $project, string $languageCode): Collection
    {
        $normalizedLanguageCode = $this->languageTokenService->normalizeTokenOrLanguage($languageCode);

        $latestVersions = TranslationValue::query()
            ->select(['translation_key_id', 'language_code'])
            ->selectRaw('MAX(version) as max_version')
            ->where('language_code', $normalizedLanguageCode)
            ->groupBy('translation_key_id', 'language_code');

        $latestValues = TranslationValue::query()
            ->from('translation_values as tv')
            ->joinSub($latestVersions, 'lv', function ($join) {
                $join->on('tv.translation_key_id', '=', 'lv.translation_key_id')
                    ->on('tv.language_code', '=', 'lv.language_code')
                    ->on('tv.version', '=', 'lv.max_version');
            })
            ->join('translation_keys as tk', 'tv.translation_key_id', '=', 'tk.id')
            ->where('tk.project_id', $project->id)
            ->orderBy(TranslationKey::displayKeyColumn('tk'))
            ->orderBy('tk.key')
            ->get(['tk.key', 'tv.translation_value', 'tv.is_ai_translation', 'tv.created_at']);

        return $latestValues->toBase()->keyBy('key');
    }

    /**
     * @return Collection<int, TranslationValue> Latest value models keyed by translation_key_id.
     */
    public function getLatestValuesForProjectLanguageModels(Project $project, string $languageCode): Collection
    {
        $normalizedLanguageCode = $this->languageTokenService->normalizeTokenOrLanguage($languageCode);

        $latestVersions = TranslationValue::query()
            ->select(['translation_key_id', 'language_code'])
            ->selectRaw('MAX(version) as max_version')
            ->where('language_code', $normalizedLanguageCode)
            ->groupBy('translation_key_id', 'language_code');

        $latestValues = TranslationValue::query()
            ->from('translation_values as tv')
            ->joinSub($latestVersions, 'lv', function ($join) {
                $join->on('tv.translation_key_id', '=', 'lv.translation_key_id')
                    ->on('tv.language_code', '=', 'lv.language_code')
                    ->on('tv.version', '=', 'lv.max_version');
            })
            ->join('translation_keys as tk', 'tv.translation_key_id', '=', 'tk.id')
            ->where('tk.project_id', $project->id)
            ->orderBy('tv.translation_key_id')
            ->get(['tv.*']);

        return $latestValues->keyBy('translation_key_id');
    }

    /**
     * @return Collection<string, TranslationValue>
     */
    public function getLatestValuesForKey(TranslationKey $translationKey): Collection
    {
        /** @var int<0, max> $translationKeyId */
        $translationKeyId = $translationKey->id;

        $latestVersions = TranslationValue::query()
            ->select(['translation_key_id', 'language_code'])
            ->selectRaw('MAX(version) as max_version')
            ->where('translation_key_id', $translationKeyId)
            ->groupBy('translation_key_id', 'language_code');

        $latestValues = TranslationValue::query()
            ->from('translation_values as tv')
            ->joinSub($latestVersions, 'lv', function ($join) {
                $join->on('tv.translation_key_id', '=', 'lv.translation_key_id')
                    ->on('tv.language_code', '=', 'lv.language_code')
                    ->on('tv.version', '=', 'lv.max_version');
            })
            ->where('tv.translation_key_id', $translationKeyId)
            ->orderBy('tv.language_code')
            ->get(['tv.*']);

        return $latestValues->keyBy('language_code');
    }

    /**
     * @return Collection<string, Collection<int, TranslationValue>>
     */
    public function getValuesForKeyGroupedByLanguage(TranslationKey $translationKey): Collection
    {
        /** @var int<0, max> $translationKeyId */
        $translationKeyId = $translationKey->id;

        $values = TranslationValue::query()
            ->where('translation_key_id', $translationKeyId)
            ->orderBy('language_code')
            ->orderByDesc('version')
            ->get();

        /** @var Collection<string, Collection<int, TranslationValue>> $groupedValues */
        $groupedValues = $values
            ->groupBy('language_code')
            ->mapWithKeys(
                static fn (Collection $group, int|string $languageCode): array => [(string) $languageCode => $group->values()]
            );

        return $groupedValues;
    }

    /**
     * @param  list<int>  $translationKeyIds
     * @return Collection<int, TranslationValue>
     */
    public function getLatestValuesForKeysByLanguage(array $translationKeyIds, string $languageCode): Collection
    {
        if ($translationKeyIds === []) {
            return collect();
        }

        $normalizedLanguageCode = $this->languageTokenService->normalizeTokenOrLanguage($languageCode);

        $latestVersions = TranslationValue::query()
            ->select(['translation_key_id', 'language_code'])
            ->selectRaw('MAX(version) as max_version')
            ->whereIn('translation_key_id', $translationKeyIds)
            ->where('language_code', $normalizedLanguageCode)
            ->groupBy('translation_key_id', 'language_code');

        $latestValues = TranslationValue::query()
            ->from('translation_values as tv')
            ->joinSub($latestVersions, 'lv', function ($join) {
                $join->on('tv.translation_key_id', '=', 'lv.translation_key_id')
                    ->on('tv.language_code', '=', 'lv.language_code')
                    ->on('tv.version', '=', 'lv.max_version');
            })
            ->orderBy('tv.translation_key_id')
            ->get(['tv.*']);

        return $latestValues->keyBy('translation_key_id');
    }

    /**
     * A null expected version requires the language to have no stored value. An AI
     * translation that repeats the current text adds no version; it only records the
     * source text and the answered question its prompt contained. A new version also keeps
     * the question it was created with, which later confirmations do not change. Restoring an
     * earlier text passes that text's own one as created_with_question_id.
     *
     * The written texts are checked against the source text in the same transaction, and all
     * translations are when the source text itself is written.
     *
     * @param  list<array{language_code: string, expected_version: int|null, value: string, reasoning?: ?string, source_value_id?: ?int, answered_question_id?: ?int, created_with_question_id?: ?int}>  $translations
     */
    public function createNextVersions(TranslationKey $translationKey, array $translations, bool $isAiTranslation = false): void
    {
        /** @var int<0, max> $translationKeyId */
        $translationKeyId = $translationKey->id;

        DB::transaction(function () use ($translationKey, $translations, $translationKeyId, $isAiTranslation): void {
            foreach ($translations as $translation) {
                $languageCode = $this->languageTokenService->normalizeTokenOrLanguage($translation['language_code']);
                $expectedVersion = $translation['expected_version'];
                $value = $translation['value'];
                $reasoning = $translation['reasoning'] ?? null;
                $answeredQuestionId = $translation['answered_question_id'] ?? null;

                $latest = TranslationValue::query()
                    ->where('translation_key_id', $translationKeyId)
                    ->where('language_code', $languageCode)
                    ->orderByDesc('version')
                    ->lockForUpdate()
                    ->first();

                $versionConflict = $expectedVersion === null
                    ? $latest !== null
                    : ($latest->version ?? 0) !== $expectedVersion;

                if ($versionConflict) {
                    throw new ConflictHttpException('Translation version conflict. Please refresh and try again.');
                }

                if ($isAiTranslation && $latest !== null && isset($translation['source_value_id']) && $value === trim($latest->translation_value)) {
                    // Preserve the author and whitespace when a revision confirms the existing text.
                    $latest->source_value_id = $translation['source_value_id'];
                    $latest->answered_question_id = $answeredQuestionId;
                    $latest->save();

                    continue;
                }

                $newTranslationValue = new TranslationValue;
                $newTranslationValue->translation_key_id = $translationKeyId;
                $newTranslationValue->language_code = $languageCode;
                $newTranslationValue->translation_value = $value;
                $newTranslationValue->is_ai_translation = $isAiTranslation;
                $newTranslationValue->version = ($expectedVersion ?? 0) + 1;
                $newTranslationValue->reasoning = $reasoning;
                $newTranslationValue->source_value_id = $translation['source_value_id'] ?? null;
                $newTranslationValue->answered_question_id = $answeredQuestionId;
                $newTranslationValue->created_with_question_id = array_key_exists('created_with_question_id', $translation) ? $translation['created_with_question_id'] : $answeredQuestionId;
                $newTranslationValue->save();
            }

            app(TranslationQaService::class)->recheck($translationKey, array_map(
                fn (array $translation): string => $this->languageTokenService->normalizeTokenOrLanguage($translation['language_code']),
                $translations,
            ));
        });
    }

    /**
     * Stores new source text. Targets without a recorded source were saved before sources were
     * tracked or before the key had one, so they are first tied to the text they were made from.
     *
     * @param  array{language_code: string, expected_version: int, value: string, reasoning?: ?string}  $translation
     */
    public function createSourceVersion(TranslationKey $translationKey, array $translation): void
    {
        DB::transaction(function () use ($translationKey, $translation): void {
            $this->createNextVersions($translationKey, [$translation]);

            $sourceLanguage = $this->languageTokenService->normalizeTokenOrLanguage($translation['language_code']);
            $sourceIds = TranslationValue::query()
                ->where('translation_key_id', $translationKey->id)
                ->where('language_code', $sourceLanguage)
                ->orderBy('version')
                ->pluck('id');

            foreach ($this->getLatestValuesForKey($translationKey) as $target) {
                if ($target->language_code !== $sourceLanguage && ! $sourceIds->contains($target->source_value_id)) {
                    $target->source_value_id = $sourceIds->last(static fn (int $id): bool => $id < $target->id) ?? $sourceIds->first();
                    $target->save();
                }
            }
        });
    }

    /**
     * The source value a target was made from, or null when it is unknown or belongs to a former default language.
     */
    public function recordedSource(TranslationValue $target, string $sourceLanguage): ?TranslationValue
    {
        return TranslationValue::query()
            ->where('language_code', $this->languageTokenService->normalizeTokenOrLanguage($sourceLanguage))
            ->find($target->source_value_id);
    }

    /**
     * Finds current targets made from an older version of the source text.
     *
     * @param  list<string>  $targetLanguages
     * @return array<string, list<int>> Key IDs by target language
     */
    public function getOutdatedKeyIdsByLanguage(int $projectId, string $sourceLanguage, array $targetLanguages): array
    {
        $outdated = [];
        $rows = TranslationValue::query()
            ->from('translation_values as target')
            ->join('translation_keys as tk', 'tk.id', '=', 'target.translation_key_id')
            ->join('translation_values as origin', 'origin.id', '=', 'target.source_value_id')
            ->where('tk.project_id', $projectId)
            ->where('origin.language_code', $sourceLanguage)
            ->whereIn('target.language_code', $targetLanguages)
            ->whereNotExists(static fn ($newer) => $newer->from('translation_values as newer_target')
                ->whereColumn('newer_target.translation_key_id', 'target.translation_key_id')
                ->whereColumn('newer_target.language_code', 'target.language_code')
                ->whereColumn('newer_target.version', '>', 'target.version'))
            ->whereExists(static fn ($newer) => $newer->from('translation_values as newer_source')
                ->whereColumn('newer_source.translation_key_id', 'origin.translation_key_id')
                ->whereColumn('newer_source.language_code', 'origin.language_code')
                ->whereColumn('newer_source.version', '>', 'origin.version'))
            ->orderBy('target.translation_key_id')
            ->get(['target.translation_key_id', 'target.language_code']);

        foreach ($rows as $row) {
            $outdated[$row->language_code][] = $row->translation_key_id;
        }

        return $outdated;
    }
}
