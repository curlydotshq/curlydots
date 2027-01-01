<?php

namespace App\Modules\Translations\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\Translations\Data\TranslationKeyDetailResponseData;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\ProjectTranslationService;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ApiTranslationQaFindingController extends Controller
{
    public function __construct(
        private TranslationQaService $qa,
        private ProjectTranslationService $translations,
    ) {}

    /**
     * Dismisses a finding for the versions of the two texts the person sees, or shows it again.
     */
    public function update(Request $request, Team $team, string $project, string $finding): TranslationKeyDetailResponseData
    {
        $projectModel = Project::query()->where('slug', $project)->where('team_id', $team->id)->firstOrFail();
        Gate::authorize('update', $projectModel);
        $data = $request->validate([
            'is_dismissed' => ['required', 'boolean'],
            'source_version' => ['required', 'integer', 'min:0'],
            'target_version' => ['required', 'integer', 'min:0'],
        ]);
        /** @var User $user */
        $user = $request->user();

        return new TranslationKeyDetailResponseData(data: $this->translations->show($this->qa->setDismissed(
            $projectModel,
            $finding,
            $user,
            (int) $data['source_version'],
            (int) $data['target_version'],
            $request->boolean('is_dismissed'),
        )));
    }

    /**
     * Queues AI retranslation for all translations currently flagged with unresolved QA
     * findings of the requested severity (optionally narrowed by the active search query).
     */
    public function retranslate(Request $request, Team $team, string $project): JsonResponse
    {
        $projectModel = Project::query()->where('slug', $project)->where('team_id', $team->id)->firstOrFail();
        Gate::authorize('update', $projectModel);

        $data = $request->validate([
            'severity' => ['required', 'string', Rule::in([TranslationQaSeverity::Error->value, TranslationQaSeverity::Warning->value])],
            'search' => ['nullable', 'string', 'max:255'],
            'missing_only' => ['sometimes', 'boolean'],
        ]);

        $defaultLanguage = $this->translations->defaultLanguage($projectModel);
        $targetLanguages = $this->translations->targetLanguages($projectModel);

        if ($defaultLanguage === null || $targetLanguages === []) {
            return response()->json([
                'data' => [
                    'queued_translations' => 0,
                    'queued_keys' => 0,
                    'languages' => [],
                ],
            ]);
        }

        $severity = TranslationQaSeverity::from((string) $data['severity']);
        $search = trim((string) ($data['search'] ?? ''));
        $missingOnly = (bool) ($data['missing_only'] ?? false);

        $latest = static fn ($values) => $values->where('version', '=', TranslationValue::query()
            ->from('translation_values as versions')->selectRaw('MAX(versions.version)')
            ->whereColumn('versions.translation_key_id', 'translation_values.translation_key_id')
            ->whereColumn('versions.language_code', 'translation_values.language_code'));

        $findingsQuery = TranslationQaFinding::query()
            ->unresolved()
            ->where('project_id', $projectModel->id)
            ->where('severity', $severity)
            ->whereIn('language_code', $targetLanguages)
            ->with('targetValue:id,version');

        if ($missingOnly) {
            $findingsQuery->whereHas('translationKey', static function ($query) use ($targetLanguages): void {
                $query->where(static function ($group) use ($targetLanguages): void {
                    foreach ($targetLanguages as $target) {
                        $group->orWhereDoesntHave('translationValues', static fn ($values) => $values->where('language_code', $target));
                    }
                });
            });
        }

        if ($search !== '') {
            $findingsQuery->whereHas('translationKey', static function ($query) use ($search, $latest): void {
                $query->where(TranslationKey::displayKeyColumn(), 'like', "%{$search}%")
                    ->orWhereHas('translationValues', static fn ($values) => $latest($values)->where('translation_value', 'like', "%{$search}%"));
            });
        }

        $findings = $findingsQuery->get(['translation_key_id', 'language_code', 'target_value_id']);

        $keyIdsByLanguage = [];
        $targetVersionsByLanguage = [];
        $uniqueKeyIds = [];
        foreach ($findings as $finding) {
            $keyId = (int) $finding->translation_key_id;
            $language = (string) $finding->language_code;
            $keyIdsByLanguage[$language][$keyId] = $keyId;
            $targetVersionsByLanguage[$language][$keyId] = (int) $finding->targetValue->version;
            $uniqueKeyIds[$keyId] = true;
        }

        $queuedTranslations = 0;
        foreach ($keyIdsByLanguage as $language => $keyIds) {
            $uniqueLanguageKeyIds = array_values($keyIds);
            $queuedTranslations += count($uniqueLanguageKeyIds);

            (new BatchTranslateTranslationKeysJob(
                translationKeyIds: $uniqueLanguageKeyIds,
                targetLanguage: $language,
                defaultLanguage: $defaultLanguage,
                processingMode: AiProcessingMode::Standard,
                targetVersions: $targetVersionsByLanguage[$language] ?? [],
                forceRetranslate: true,
                overwriteManual: true,
            ))->dispatchTracked([$projectModel->id]);
        }

        return response()->json([
            'data' => [
                'queued_translations' => $queuedTranslations,
                'queued_keys' => count($uniqueKeyIds),
                'languages' => array_keys($keyIdsByLanguage),
            ],
        ]);
    }
}
