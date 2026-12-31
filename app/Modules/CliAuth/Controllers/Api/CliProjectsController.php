<?php

namespace App\Modules\CliAuth\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CliProjectsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $cliToken = $request->attributes->get('cli_token');

        $user = $request->user();

        if (! $cliToken instanceof CliToken && $user === null) {
            return response()->json([
                'message' => 'Unauthorized',
            ], 401);
        }

        $user?->loadMissing('teams:id');

        $projects = Project::query()
            ->select(['id', 'public_id', 'name', 'slug', 'team_id'])
            ->with('team:id,public_id,name')
            ->get()
            ->filter(fn (Project $project) => Gate::allows('view', $project))
            ->values()
            ->map(function (Project $project) {
            return [
                'id' => $project->public_id,
                'name' => $project->name,
                'slug' => $project->slug,
                'team' => [
                    'id' => $project->team->public_id,
                    'name' => $project->team->name,
                ],
            ];
            });

        return response()->json([
            'data' => $projects,
        ]);
    }
}
