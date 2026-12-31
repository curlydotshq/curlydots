<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Models\User;
use App\Modules\Projects\Services\ProjectResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

abstract class ProjectTool extends Tool
{
    protected const ABILITY = 'mcp:read';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->string()->description('Public project UUID. Omit when using both slugs.'),
            'team_slug' => $schema->string()->description('Team slug paired with project_slug.'),
            'project_slug' => $schema->string()->description('Project slug paired with team_slug.'),
        ];
    }

    final public function handle(Request $request, ProjectResolver $projects): Response|ResponseFactory
    {
        $input = $request->validate([
            'project_id' => 'required_without:team_slug|uuid|prohibits:team_slug,project_slug',
            'team_slug' => 'required_without:project_id|string',
            'project_slug' => 'required_without:project_id|string',
        ]);
        $user = $request->user();
        if (! $user instanceof User) {
            return Response::error('Authentication required.');
        }

        if (! $user->tokenCan(static::ABILITY)) {
            return Response::error('This token requires '.static::ABILITY.'.');
        }

        try {
            $project = isset($input['project_id'])
                ? $projects->byId($user, $input['project_id'])
                : $projects->bySlugs($user, $input['team_slug'], $input['project_slug']);

            return Response::structured($this->execute($request, $project));
        } catch (ModelNotFoundException) {
            return Response::error('Project, translation key or question not found.');
        } catch (UnprocessableEntityHttpException|ConflictHttpException|InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    /** @return array<string, mixed> */
    abstract protected function execute(Request $request, Project $project): array;
}
