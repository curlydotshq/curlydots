<?php

namespace App\Modules\Translations\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Modules\Translations\Requests\TranslationInitialImportRequest;
use App\Modules\Translations\Services\TranslationInitialImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class TranslationInitialImportController extends Controller
{
    public function __construct(private TranslationInitialImportService $importService) {}

    public function store(TranslationInitialImportRequest $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        /** @var array{
         *     source_language: string,
         *     entries: list<array{
         *         translationKey: string,
         *         sourceValue: string,
         *         codeContext?: string|list<string|array{filePath?: string, lineNumber?: int, snippet?: string}>|null,
         *         translations?: array<string, string>
         *     }>,
         *     current_batch?: int,
         *     total_batch?: int,
         *     import_id?: ?string
         * } $validated
         */
        $validated = $request->validated();
        $isFinalBatch = (int) ($validated['current_batch'] ?? 1) === (int) ($validated['total_batch'] ?? 1);

        $result = $this->importService->importBatch(
            $project,
            $validated['source_language'],
            $validated['entries'],
            $isFinalBatch,
            isset($validated['import_id']) ? (string) $validated['import_id'] : null,
        );

        return response()->json(['data' => $result]);
    }
}
