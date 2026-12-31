<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Models\User;
use App\Modules\Projects\Services\ProjectSettingsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[IsReadOnly]
#[Name('list_projects')]
#[Description('List accessible projects, public IDs, team slugs and configured languages.')]
class ListProjectsTool extends Tool
{
    public function handle(Request $request, ProjectSettingsService $settings): Response|ResponseFactory
    {
        $data = $request->validate(['team_slug' => 'sometimes|required|string']);
        $user = $request->user();
        if (! $user instanceof User) {
            return Response::error('Authentication required.');
        }
        if (! $user->tokenCan('mcp:read')) {
            return Response::error('This token requires mcp:read.');
        }

        $projects = $user->accessibleProjects()->with(['team', 'settings'])
            ->when(isset($data['team_slug']), fn ($q) => $q->whereRelation('team', 'slug', $data['team_slug']))
            ->orderBy('projects.name')->get();

        return Response::structured(['projects' => $projects->map(function (Project $project) use ($settings): array {
            try {
                $configured = $settings->fromSettings($project->settings);
            } catch (UnprocessableEntityHttpException|\InvalidArgumentException) {
                $configured = null;
            }

            return [
                'project_id' => $project->public_id, 'slug' => $project->slug, 'name' => $project->name,
                'team_slug' => $project->team->slug, 'default_language' => $configured?->default_language,
                'translated_languages' => $configured->translated_languages ?? [],
            ];
        })->all()]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ['team_slug' => $schema->string()];
    }
}
