<?php

namespace App\Modules\Translations\Builders;

use App\Modules\Projects\Services\LanguageCatalogService;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Data\TranslationKeyDetailData;
use App\Modules\Translations\Data\TranslationLanguageData;
use App\Modules\Translations\Data\TranslationQaFindingData;
use App\Modules\Translations\Data\TranslationValueHistoryData;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\ProjectGlossaryService;
use Illuminate\Support\Collection;

class TranslationKeyDetailBuilder
{
    public function __construct(
        private TranslationValueRepository $translationValueRepository,
        private ProjectSettingsService $projectSettingsService,
        private LanguageTokenService $languageTokenService,
        private LanguageCatalogService $languageCatalogService,
        private ProjectGlossaryService $glossary,
    ) {}

    public function build(TranslationKey $translationKey): TranslationKeyDetailData
    {
        $valuesByLanguage = $this->translationValueRepository->getValuesForKeyGroupedByLanguage($translationKey);

        $project = $translationKey->project()->firstOrFail();
        $languageCodes = $this->projectSettingsService->getOrderedLanguages($project);

        $findings = $translationKey->qaFindings()->with(['sourceValue', 'targetValue'])->orderBy('severity')->orderBy('id')->get()->groupBy('language_code');

        $translations = [];
        foreach ($languageCodes as $languageCode) {
            /** @var Collection<int, TranslationValue> $languageValues */
            $languageValues = $valuesByLanguage->get($languageCode, collect());
            $translationValue = $languageValues->first();
            $latestVersion = $translationValue === null ? 0 : (int) $translationValue->version;

            /** @var list<TranslationValueHistoryData> $valueHistory */
            $valueHistory = array_values(
                $languageValues
                    ->filter(static fn (TranslationValue $value): bool => (int) $value->version < $latestVersion)
                    ->values()
                    ->map(static fn (TranslationValue $value): TranslationValueHistoryData => new TranslationValueHistoryData(
                        version: (int) $value->version,
                        created_at: $value->created_at?->toIso8601String(),
                        value: (string) $value->translation_value,
                        is_ai_translation: (bool) $value->is_ai_translation,
                    ))
                    ->all()
            );

            /** @var Collection<int, TranslationQaFinding> $languageFindings */
            $languageFindings = $findings->get($languageCode, collect());
            $glossaryEntries = $languageFindings->contains('check_type', TranslationQaCheck::TerminologyInconsistency)
                ? $this->glossary->entries($project, $languageCode)
                : [];

            $translations[] = new TranslationLanguageData(
                language_code: $languageCode,
                language_name: $this->languageNameForCode($languageCode),
                value: $translationValue === null ? '' : (string) $translationValue->translation_value,
                latest_version: $latestVersion,
                latest_created_at: $translationValue?->created_at?->toIso8601String(),
                latest_is_ai_translation: $translationValue !== null && (bool) $translationValue->is_ai_translation,
                updated_at: $translationValue?->updated_at?->toIso8601String(),
                value_history: $valueHistory,
                qa_findings: array_values($languageFindings->map(fn (TranslationQaFinding $finding): TranslationQaFindingData => TranslationQaFindingData::fromModel(
                    $finding,
                    $this->glossary->entryFor($finding, $glossaryEntries),
                ))->all()),
            );
        }

        return new TranslationKeyDetailData(
            id: $translationKey->public_id,
            key: $translationKey->key,
            languages_count: count($languageCodes),
            languages: $languageCodes,
            has_context: $translationKey->hasContext(),
            context: $translationKey->context,
            created_at: $translationKey->created_at?->toIso8601String(),
            translations: $translations,
        );
    }

    private function languageNameForCode(string $languageCode): string
    {
        $parsedLanguage = $this->languageTokenService->parseTokenOrLanguage($languageCode);
        $label = $this->languageCatalogService->labelForTag($parsedLanguage['l']);

        if ($parsedLanguage['f'] === null) {
            return $label;
        }

        return sprintf('%s (%s)', $label, ucfirst($parsedLanguage['f']));
    }
}
