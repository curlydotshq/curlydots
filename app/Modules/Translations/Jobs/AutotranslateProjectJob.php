<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use App\Modules\Translations\Services\TranslationQuestionService;
use App\Modules\Translations\Services\TranslationTruncationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatches missing translations, translations of a changed source text, and AI
 * translations a newer answer to a question outdated, per target language. Scheduled
 * runs skip missing translations of recent keys.
 */
class AutotranslateProjectJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const KEY_AGE_THRESHOLD_MINUTES = 30;

    /** @var list<string>|null */
    public ?array $onlyLanguages = null;

    public bool $includeRecentKeys = false;

    public int $uniqueFor = 60;

    /**
     * @param  list<string>|null  $onlyLanguages
     */
    public function __construct(
        public int $projectId,
        ?array $onlyLanguages = null,
        bool $includeRecentKeys = false,
    ) {
        $this->onlyLanguages = $onlyLanguages;
        $this->includeRecentKeys = $includeRecentKeys;
    }

    public function uniqueId(): string
    {
        $languages = $this->onlyLanguages;
        if ($languages !== null) {
            sort($languages, SORT_STRING);
        }

        return json_encode([$this->projectId, $languages, $this->includeRecentKeys], JSON_THROW_ON_ERROR);
    }

    public function handle(
        ProjectSettingsService $projectSettingsService,
        ?TranslationDispatchLockService $translationDispatchLockService = null,
        TranslationValueRepository $translationValues = new TranslationValueRepository,
    ): void {
        $project = Project::query()->find($this->projectId);

        if ($project === null) {
            return;
        }

        $settings = $projectSettingsService->getForProject($project);

        $targetLanguages = array_values(array_filter(
            $settings->translated_languages,
            fn (string $language): bool => $language !== $settings->default_language
                && ($this->onlyLanguages === null || in_array($language, $this->onlyLanguages, true)),
        ));

        if ($targetLanguages === []) {
            return;
        }

        $translationKeys = TranslationKey::query()
            ->where('project_id', $this->projectId)
            ->unless($this->includeRecentKeys, static fn ($query) => $query
                ->where('created_at', '<', now()->subMinutes(self::KEY_AGE_THRESHOLD_MINUTES)))
            ->get();

        /** @var list<int> $translationKeyIds */
        $translationKeyIds = $translationKeys->pluck('id')->all();

        $existingLanguagesByKey = TranslationValue::query()
            ->whereIn('translation_key_id', $translationKeyIds)
            ->select(['translation_key_id', 'language_code'])
            ->distinct()
            ->get()
            ->groupBy('translation_key_id')
            ->map(static fn ($values) => $values->pluck('language_code')->all());

        $keyIdsByLanguage = $translationValues->getOutdatedKeyIdsByLanguage($this->projectId, $settings->default_language, $targetLanguages);

        foreach ($translationKeys as $translationKey) {
            /** @var list<string> $existingLanguages */
            $existingLanguages = $existingLanguagesByKey->get($translationKey->id, []);

            if (! in_array($settings->default_language, $existingLanguages, true)) {
                continue;
            }

            foreach ($targetLanguages as $targetLanguage) {
                if (! in_array($targetLanguage, $existingLanguages, true)) {
                    $keyIdsByLanguage[$targetLanguage][] = $translationKey->id;
                }
            }
        }

        foreach (app(TranslationQuestionService::class)->outdatedKeyIds($this->projectId, $targetLanguages) as $language => $keyIds) {
            $keyIdsByLanguage[$language] = array_values(array_unique([...$keyIdsByLanguage[$language] ?? [], ...$keyIds]));
        }

        foreach ($keyIdsByLanguage as $language => $keyIds) {
            $keyIds = app(TranslationTruncationService::class)->withoutExhausted($keyIds, $language, $settings->default_language);

            if ($translationDispatchLockService !== null) {
                $keyIds = $translationDispatchLockService->reserveMany($keyIds, $language);
            }

            if ($keyIds === []) {
                continue;
            }

            $batch = new BatchTranslateTranslationKeysJob(
                translationKeyIds: $keyIds,
                targetLanguage: $language,
                defaultLanguage: $settings->default_language,
            );
            $batch->dispatchTracked([$this->projectId]);
        }
    }
}
