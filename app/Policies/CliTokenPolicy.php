<?php

namespace App\Policies;

use App\Enums\TeamRole;
use App\Models\User;
use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Auth\Access\Response;

class CliTokenPolicy
{
    public function update(User $user, CliToken $token): bool
    {
        return $this->canManage($user, $token);
    }

    public function reactivate(User $user, CliToken $token): Response
    {
        if (! $this->canManage($user, $token)) {
            return Response::deny();
        }

        return $token->ownerHasTeamAccess()
            ? Response::allow()
            : Response::deny('The creator of this token is no longer a member of the team.');
    }

    public function delete(User $user, CliToken $token): bool
    {
        return $this->canManage($user, $token);
    }

    protected function canManage(User $user, CliToken $token): bool
    {
        $isCreator = $token->user_id === $user->id;
        $team = $token->scopedTeam();

        if ($team === null) {
            return $isCreator;
        }

        if ($isCreator) {
            return $team->hasMember($user);
        }

        return $user->teams()
            ->wherePivotIn('role', [TeamRole::Admin->value, TeamRole::Owner->value])
            ->where('teams.id', $team->id)
            ->exists();
    }
}
