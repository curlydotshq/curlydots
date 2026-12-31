<?php

namespace App\Modules\Translations\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Modules\Translations\Data\PaginationMetaData;
use App\Modules\Translations\Data\ProjectReferenceData;
use App\Modules\Translations\Data\ProjectTranslationKeysIndexResponseData;
use App\Modules\Translations\Data\TranslationKeyData;
use App\Modules\Translations\Data\TranslationKeyDetailResponseData;
use App\Modules\Translations\Data\TranslationKeysFiltersData;
use App\Modules\Translations\Data\TranslationQaCountsData;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Exceptions\AiTranslationPausedException;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Requests\UpdateTranslationValuesRequest;
use App\Modules\Translations\Services\ProjectTranslationService;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ApiProjectTranslationsController extends Controller
{
    public function __construct(private ProjectTranslationService $translations, private TranslationQaService $qa) {}

    /**
     * Return paginated translation keys for a project as JSON.
     */
    public function index(Request $request, Team $team, string $project): ProjectTranslationKeysIndexResponseData
    {
        $projectModel = Project::query()
            ->where('slug', $project)
            ->where('team_id', $team->id)
            ->firstOrFail();
        Gate::authorize('view', $projectModel);

        $search = (string) $request->query('search', '');
        $sort = (string) $request->query('sort', 'key_asc');
        $missingOnly = $request->boolean('missing_only');
        $qaSeverity = TranslationQaSeverity::tryFrom((string) $request->query('qa', ''));
        $perPage = (int) $request->query('per_page', 15);

        // Clamp per_page to reasonable bounds
        $perPage = max(10, min(100, $perPage));

        $keysPaginator = $this->translations->search(
            $projectModel, $search, $perPage, missingOnly: $missingOnly, descending: $sort === 'key_desc', qaSeverity: $qaSeverity,
        );
        $defaultLanguage = $this->translations->defaultLanguage($projectModel);
        $targetLanguages = $this->translations->targetLanguages($projectModel);
        $keysPaginator->getCollection()->load(['qaFindings' => static fn (Relation $findings) => $findings->unresolved()->whereIn('language_code', $targetLanguages)]);
        $counts = array_intersect_key($this->qa->counts([$projectModel->id])[$projectModel->id] ?? [], array_flip($targetLanguages));

        $keys = $keysPaginator->getCollection()->map(function (TranslationKey $key) use ($defaultLanguage) {
            $languages = $key->translationValues->pluck('language_code')->all();
            $languagesCount = count($languages);
            $defaultTranslation = $defaultLanguage !== null
                ? $key->translationValues->firstWhere('language_code', $defaultLanguage)?->translation_value
                : null;

            return new TranslationKeyData(
                id: $key->public_id,
                key: $key->key,
                languages_count: $languagesCount,
                languages: $languages,
                has_context: $key->hasContext(),
                context: $key->context,
                created_at: $key->created_at?->toIso8601String(),
                qa: array_values($key->qaFindings->groupBy('language_code')->map(static fn (Collection $findings, string $language): TranslationQaCountsData => new TranslationQaCountsData(
                    language: $language,
                    errors: $findings->where('severity', TranslationQaSeverity::Error)->count(),
                    warnings: $findings->where('severity', TranslationQaSeverity::Warning)->count(),
                ))->all()),
                default_translation: $defaultTranslation,
            );
        })->values()->all();

        return new ProjectTranslationKeysIndexResponseData(
            data: $keys,
            meta: new PaginationMetaData(
                current_page: $keysPaginator->currentPage(),
                last_page: $keysPaginator->lastPage(),
                per_page: $keysPaginator->perPage(),
                total: $keysPaginator->total(),
            ),
            filters: new TranslationKeysFiltersData(
                search: $search !== '' ? $search : null,
                sort: $sort,
                missing_only: $missingOnly,
                qa: $qaSeverity?->value,
            ),
            project: new ProjectReferenceData(
                id: $projectModel->public_id,
                name: $projectModel->name,
                slug: $projectModel->slug,
                default_language: $defaultLanguage,
                target_languages: $targetLanguages,
            ),
            qa: new TranslationQaCountsData(
                language: null,
                errors: array_sum(array_column($counts, 'errors')),
                warnings: array_sum(array_column($counts, 'warnings')),
            ),
            ai_paused_reason: $this->translations->pausedReason($projectModel),
        );
    }

    public function show(Request $request, Team $team, string $project, TranslationKey $translationKey): TranslationKeyDetailResponseData
    {
        $projectModel = Project::query()
            ->where('slug', $project)
            ->where('team_id', $team->id)
            ->firstOrFail();
        Gate::authorize('view', $projectModel);

        $translationKey = $this->translations->key($projectModel, $translationKey->public_id, null);

        return new TranslationKeyDetailResponseData(
            data: $this->translations->show($translationKey),
        );
    }

    public function storeValues(
        UpdateTranslationValuesRequest $request,
        Team $team,
        string $project,
        TranslationKey $translationKey,
    ): TranslationKeyDetailResponseData {
        $projectModel = Project::query()->where('slug', $project)->where('team_id', $team->id)->firstOrFail();

        $translationKey = $this->translations->key($projectModel, $translationKey->public_id, null);

        return new TranslationKeyDetailResponseData(
            data: $this->translations->updateValues($translationKey, $request->validated('translations')),
        );
    }

    public function translate(Request $request, Team $team, string $project): JsonResponse
    {
        $projectModel = Project::query()
            ->where('slug', $project)
            ->where('team_id', $team->id)
            ->firstOrFail();
        Gate::authorize('update', $projectModel);

        $data = $request->validate([
            'key_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'key_ids.*' => ['required', 'uuid'],
            ...ProjectTranslationService::translateOptionRules(),
        ]);

        /** @var list<string> $keyIds */
        $keyIds = $data['key_ids'];
        /** @var list<string>|null $languages */
        $languages = $data['languages'] ?? null;
        $mode = (string) ($data['mode'] ?? ProjectTranslationService::TRANSLATE_MODE_MISSING_ONLY);

        $keys = $this->translations->resolveKeys($projectModel, keyIds: $keyIds);

        try {
            $result = $this->translations->translateKeys($projectModel, $keys, $languages, $mode);
        } catch (AiTranslationPausedException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'reason' => $exception->reason,
            ], 409);
        }

        return response()->json(['data' => $result]);
    }

    public function destroy(Request $request, Team $team, string $project, TranslationKey $translationKey): Response
    {
        $projectModel = Project::query()
            ->where('slug', $project)
            ->where('team_id', $team->id)
            ->firstOrFail();
        Gate::authorize('update', $projectModel);

        $translationKey = $this->translations->key($projectModel, $translationKey->public_id, null);
        $this->translations->deleteKey($translationKey);

        return response()->noContent();
    }
}
