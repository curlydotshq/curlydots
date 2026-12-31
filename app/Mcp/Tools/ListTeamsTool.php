<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Modules\Teams\Data\TeamData;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('list_teams')]
#[Description('List your teams with membership roles.')]
class ListTeamsTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return Response::error('Authentication required.');
        }
        if (! $user->tokenCan('mcp:read')) {
            return Response::error('This token requires mcp:read.');
        }

        return Response::structured(['teams' => TeamData::collect($user->teams()->orderBy('name')->get())->toArray()]);
    }
}
