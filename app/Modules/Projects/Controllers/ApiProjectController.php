<?php

namespace App\Modules\Projects\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Modules\Projects\Data\ProjectData;
use App\Modules\Projects\Data\ProjectDestroyResponseData;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Data\ProjectStoreResponseData;
use App\Modules\Projects\Data\ProjectsIndexResponseData;
use App\Modules\Projects\Data\ProjectUpdateResponseData;
use App\Modules\Projects\Requests\DestroyProjectRequest;
use App\Modules\Projects\Requests\StoreProjectRequest;
use App\Modules\Projects\Requests\UpdateProjectRequest;
use App\Modules\Projects\Services\ProjectDeletionService;
use App\Modules\Projects\Services\ProjectResolver;
use App\Modules\Projects\Services\ProjectSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ApiProjectController extends Controller
{
    public function __construct(private ProjectResolver $projects) {}
    /**
     * Return the team's projects as JSON.
     */
    public function index(Team $team): ProjectsIndexResponseData
    {
        $projects = $team->projects()->orderBy('name')->get();

        $projectData = $projects
            ->map(static fn (Project $project): ProjectData => ProjectData::fromModel($project))
            ->all();

        return new ProjectsIndexResponseData(
            data: $projectData,
        );
    }

    /**
     * Store a newly created project via API.
     */
    public function store(StoreProjectRequest $request, Team $team, ProjectSettingsService $projectSettingsService): ProjectStoreResponseData
    {
        $validated = $request->validated();

        $settings = $validated['settings'];

        $project = DB::transaction(function () use ($team, $validated, $projectSettingsService, $settings): Project {
            // Generate unique slug
            $slug = $this->generateUniqueSlug($validated['name']);

            // Create the project
            $project = Project::create([
                'team_id' => $team->id,
                'name' => $validated['name'],
                'slug' => $slug,
            ]);

            $projectSettingsService->saveForProject($project, new ProjectSettingsData(
                default_language: $settings['default_language'],
                translated_languages: $settings['translated_languages'],
                target_language_rules: $settings['target_language_rules'] ?? [],
                translation_rules: $settings['translation_rules'],
                translation_context: $settings['translation_context'],
                cdn_output_format: $settings['cdn_output_format'],
                cdn_output_transformer: '',
            ));

            return $project;
        });

        return new ProjectStoreResponseData(
            data: ProjectData::fromModel($project),
            message: 'Project created successfully.',
        );
    }

    /**
     * Rename an existing project while keeping its slug immutable.
     */
    public function update(UpdateProjectRequest $request, Team $team, string $project): ProjectUpdateResponseData
    {
        $projectModel = $this->projects->bySlugs($request->user(), $team->slug, $project);

        Gate::authorize('rename', $projectModel);

        /** @var array{name: string, expected_project_id?: string} $validated */
        $validated = $request->validated();
        $expectedProjectId = $validated['expected_project_id'] ?? null;

        $updated = DB::transaction(static function () use ($projectModel, $validated, $expectedProjectId): Project {
            $locked = Project::query()
                ->whereKey($projectModel->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new NotFoundHttpException('Project not found.');
            }

            if ($expectedProjectId !== null && $locked->public_id !== $expectedProjectId) {
                throw new ConflictHttpException('Project details changed. Refresh the page before renaming.');
            }

            $locked->update([
                'name' => $validated['name'],
            ]);

            return $locked->refresh();
        });

        return new ProjectUpdateResponseData(
            data: ProjectData::fromModel($updated),
            message: 'Project renamed successfully.',
        );
    }

    /**
     * Permanently delete a project and queue cleanup of its published CDN artifacts.
     */
    public function destroy(
        DestroyProjectRequest $request,
        Team $team,
        string $project,
        ProjectDeletionService $projectDeletionService,
    ): ProjectDestroyResponseData {
        $projectModel = $this->projects->bySlugs($request->user(), $team->slug, $project);

        Gate::authorize('delete', $projectModel);

        /** @var array{expected_project_id: string, confirm_name: string} $validated */
        $validated = $request->validated();

        $projectDeletionService->delete(
            project: $projectModel,
            request: $request,
            expectedProjectId: $validated['expected_project_id'],
            confirmName: $validated['confirm_name'],
        );

        return new ProjectDestroyResponseData(
            message: 'Project deleted successfully.',
        );
    }

    /**
     * Generate a unique slug from the given name.
     */
    private function generateUniqueSlug(string $name): string
    {
        $baseSlug = Str::slug($name);
        $slug = $baseSlug;

        while (Project::where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.Str::lower(Str::random(6));
        }

        return $slug;
    }
}
