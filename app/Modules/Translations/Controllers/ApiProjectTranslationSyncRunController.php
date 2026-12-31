<?php

namespace App\Modules\Translations\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Modules\Translations\Data\TranslationSyncRunData;
use App\Modules\Translations\Data\TranslationSyncRunStoreResponseData;
use App\Modules\Translations\Requests\StoreProjectTranslationSyncRunRequest;
use App\Modules\Translations\Services\TranslationSyncImportService;
use Illuminate\Http\JsonResponse;

class ApiProjectTranslationSyncRunController extends Controller
{
    public function store(
        StoreProjectTranslationSyncRunRequest $request,
        Team $team,
        string $project,
        TranslationSyncImportService $translationSyncImportService,
    ): JsonResponse {
        $projectModel = Project::query()
            ->where('slug', $project)
            ->where('team_id', $team->id)
            ->firstOrFail();

        $token = $request->user()?->currentAccessToken();
        if (
            $token !== null
            && ! $token->can('mcp:write')
            && ! $token->can(sprintf('translation-sync:project:%d', $projectModel->id))
        ) {
            abort(403, 'This token is not scoped to this project.');
        }

        $run = $translationSyncImportService->startCliRun(
            $projectModel,
            $request->sourceLanguage(),
            $request->validated('keys'),
            $request->idempotencyKey(),
        );

        $response = new TranslationSyncRunStoreResponseData(
            data: new TranslationSyncRunData(
                run_id: $run->public_id,
                status: $run->status,
                imported_keys_count: (int) $run->imported_keys_count,
                queued_batches_count: (int) $run->queued_batches_count,
            ),
        );

        return response()->json($response->toArray(), 202);
    }
}
