<?php

namespace App\Modules\Translations\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Modules\Translations\Data\GlossaryEntryResponseData;
use App\Modules\Translations\Data\GlossaryIndexResponseData;
use App\Modules\Translations\Data\PaginationMetaData;
use App\Modules\Translations\Enums\GlossaryEntryOrigin;
use App\Modules\Translations\Requests\SaveGlossaryEntryRequest;
use App\Modules\Translations\Services\ProjectGlossaryService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ApiProjectGlossaryController extends Controller
{
    public function __construct(private ProjectGlossaryService $glossary) {}

    public function index(Request $request, Team $team, string $project): GlossaryIndexResponseData
    {
        $projectModel = $this->project($team, $project, 'view');
        $data = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'target_language' => ['sometimes', 'nullable', 'string', 'max:191'],
            'origin' => ['sometimes', 'nullable', Rule::enum(GlossaryEntryOrigin::class)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $entries = $this->glossary->list(
            $projectModel,
            $data['search'] ?? null,
            $data['target_language'] ?? null,
            GlossaryEntryOrigin::tryFrom($data['origin'] ?? ''),
            (int) ($data['page'] ?? 1),
        );

        return new GlossaryIndexResponseData(
            data: $entries->items(),
            meta: new PaginationMetaData(
                current_page: $entries->currentPage(),
                last_page: $entries->lastPage(),
                per_page: $entries->perPage(),
                total: $entries->total(),
            ),
        );
    }

    public function store(SaveGlossaryEntryRequest $request, Team $team, string $project): GlossaryEntryResponseData
    {
        return new GlossaryEntryResponseData(data: $this->glossary->create(
            $this->project($team, $project, 'update'),
            $request->validated('source_language'),
            $request->validated('target_language'),
            $request->validated('term'),
            $request->senses(),
        ));
    }

    public function update(SaveGlossaryEntryRequest $request, Team $team, string $project): GlossaryEntryResponseData
    {
        return new GlossaryEntryResponseData(data: $this->glossary->update(
            $this->project($team, $project, 'update'),
            $request->validated('source_language'),
            $request->validated('target_language'),
            $request->validated('original_term'),
            $request->validated('term'),
            $request->senses(),
        ));
    }

    public function destroy(Request $request, Team $team, string $project): Response
    {
        $projectModel = $this->project($team, $project, 'update');
        $data = $request->validate([
            'source_language' => ['required', 'string', 'max:191'],
            'target_language' => ['required', 'string', 'max:191'],
            'term' => ['required', 'string', 'max:255'],
        ]);
        $this->glossary->delete($projectModel, $data['source_language'], $data['target_language'], $data['term']);

        return response()->noContent();
    }

    private function project(Team $team, string $slug, string $ability): Project
    {
        $project = Project::query()->where('slug', $slug)->where('team_id', $team->id)->firstOrFail();
        Gate::authorize($ability, $project);

        return $project;
    }
}
