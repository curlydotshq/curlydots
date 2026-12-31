<?php

namespace App\Modules\Translations\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Actions\StoreTranslationKeys;
use App\Modules\Translations\Exceptions\AiTranslationPausedException;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Requests\TranslationKeyUploadRequest;
use App\Modules\Translations\Resources\ExistingKeysResponseData;
use App\Modules\Translations\Resources\TranslationKeyUploadResponseData;
use App\Modules\Translations\Services\ProjectTranslationService;
use App\Modules\Translations\Services\TranslationKeyUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Optional;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class TranslationKeyUploadController extends Controller
{
    public function __construct(
        private TranslationKeyUploadService $uploadService,
        private StoreTranslationKeys $storeTranslationKeys,
    ) {}

    /**
     * List project keys, optionally including keys with a source and their current source texts.
     */
    public function index(
        Request $request,
        Project $project,
        ProjectSettingsService $settings,
        TranslationValueRepository $values,
    ): JsonResponse {
        Gate::authorize('view', $project);

        $keys = $this->uploadService->getExistingKeys($project);
        $sourceKeys = new Optional;
        if ($request->boolean('includeSourceKeys')) {
            $sourceLanguage = $settings->getDefaultLanguage($project);
            $sourceKeys = $this->uploadService->getExistingSourceKeys($project, $sourceLanguage)->all();
        }

        $sourceValues = new Optional;
        if ($request->boolean('includeSourceValues')) {
            try {
                $sourceValues = $values->getLatestValuesForProjectLanguage($project, $settings->getForProject($project)->default_language);
            } catch (UnprocessableEntityHttpException) {
                // Incomplete settings do not block uploads, so they do not block this list either.
            }
        }

        return (new ExistingKeysResponseData($keys->all(), $sourceKeys, $sourceValues))->toResponse($request);
    }

    /**
     * Upload translation keys for a project.
     */
    public function store(TranslationKeyUploadRequest $request, Project $project): JsonResponse
    {
        if (! $request->attributes->has('cli_token')) {
            return $this->storeSanctumBatch($request, $project);
        }

        Gate::authorize('update', $project);

        /** @var array{
         *   entries: list<array{
         *     translationKey: string,
         *     sourceValue: string,
         *     sourceLanguage: string,
         *     codeContext?: string|list<string|array{
         *       filePath?: string,
         *       lineNumber?: int,
         *       snippet?: string
         *     }>
         *   }>
         * } $payload
         */
        $payload = $request->validated();
        $result = $this->storeTranslationKeys->execute($project, $payload);

        return (new TranslationKeyUploadResponseData(
            accepted: $result['accepted'],
            skipped: $result['skipped'],
            duplicates: $result['duplicates'],
        ))->toResponse($request);
    }

    private function storeSanctumBatch(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'entries' => 'required|array|list|min:1|max:500',
            'entries.*.translationKey' => 'required|string|max:255|distinct:strict',
            'entries.*.sourceValue' => 'required|string|max:10000',
            'entries.*.sourceLanguage' => 'required|string|max:191',
            'entries.*.codeContext' => 'sometimes|array',
            'current_batch' => 'required_with:total_batch|integer|min:1',
            'total_batch' => 'required_with:current_batch|integer|gte:current_batch',
        ]);
        /** @var list<array{translationKey:string, sourceValue:string, sourceLanguage:string, codeContext?:array<mixed>}> $batch */
        $batch = $data['entries'];
        $entries = array_map(static fn (array $entry): array => [
            'key' => $entry['translationKey'],
            'value' => $entry['sourceValue'],
            'source_language' => $entry['sourceLanguage'],
            ...! empty($entry['codeContext']) ? ['context' => json_encode($entry['codeContext'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)] : [],
        ], $batch);

        $lastBatch = (int) ($data['current_batch'] ?? 1) === (int) ($data['total_batch'] ?? 1);

        return response()->json(['data' => app(ProjectTranslationService::class)->upsert($project, $entries, translate: $lastBatch)]);
    }

    /**
     * Queue AI batch translations for selected keys by name or UUID (CLI / token API).
     */
    public function translate(Request $request, Project $project, ProjectTranslationService $translations): JsonResponse
    {
        $this->authorizeProjectWrite($request, $project, 'update');

        $data = $request->validate([
            'keys' => ['required_without:key_ids', 'array', 'list', 'min:1', 'max:100'],
            'keys.*' => ['required', 'string', 'max:255'],
            'key_ids' => ['required_without:keys', 'array', 'list', 'min:1', 'max:100'],
            'key_ids.*' => ['required', 'uuid'],
            ...ProjectTranslationService::translateOptionRules(),
        ]);

        /** @var list<string> $keyIds */
        $keyIds = $data['key_ids'] ?? [];
        /** @var list<string> $keyNames */
        $keyNames = $data['keys'] ?? [];
        if (count($keyIds) + count($keyNames) > 100) {
            throw ValidationException::withMessages([
                'keys' => 'You can translate at most 100 keys per request.',
            ]);
        }
        /** @var list<string>|null $languages */
        $languages = $data['languages'] ?? null;
        $mode = (string) ($data['mode'] ?? ProjectTranslationService::TRANSLATE_MODE_MISSING_ONLY);

        $keys = $translations->resolveKeys($project, keyIds: $keyIds, keyNames: $keyNames);

        try {
            $result = $translations->translateKeys($project, $keys, $languages, $mode);
        } catch (AiTranslationPausedException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'reason' => $exception->reason,
            ], 409);
        }

        return response()->json(['data' => $result]);
    }

    /**
     * Permanently delete a single translation key by name or UUID (CLI / token API).
     */
    public function destroy(Request $request, Project $project, ProjectTranslationService $translations): JsonResponse
    {
        $this->authorizeProjectWrite($request, $project, 'update');

        $data = $request->validate([
            'key' => ['required_without:key_id', 'string', 'max:255', 'prohibits:key_id'],
            'key_id' => ['required_without:key', 'uuid'],
        ]);

        $translationKey = $translations->key($project, $data['key_id'] ?? null, $data['key'] ?? null);
        $result = $translations->deleteKey($translationKey);

        return response()->json(['data' => $result]);
    }

    private function authorizeProjectWrite(Request $request, Project $project, string $ability): void
    {
        $allowed = Gate::allows($ability, $project);
        if (! $allowed && ! $request->attributes->has('cli_token')) {
            abort(404);
        }

        Gate::authorize($ability, $project);
    }
}
