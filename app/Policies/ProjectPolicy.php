<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;
use App\Modules\CliAuth\Models\CliToken;

class ProjectPolicy
{
    public function view(?User $user, Project $project): bool
    {
        return $this->canAccessProject($user, $project);
    }

    public function update(?User $user, Project $project): bool
    {
        return $this->canAccessProject($user, $project);
    }

    public function rename(?User $user, Project $project): bool
    {
        return $this->canManageLifecycle($user, $project);
    }

    public function delete(?User $user, Project $project): bool
    {
        return $this->canManageLifecycle($user, $project);
    }

    public function create(?User $user): bool
    {
        return $user !== null;
    }

    private function canManageLifecycle(?User $user, Project $project): bool
    {
        if (request()->attributes->get('cli_token') instanceof CliToken) {
            return false;
        }

        if ($user === null) {
            return false;
        }

        return $project->team->isAdminOrOwner($user);
    }

    private function canAccessProject(?User $user, Project $project): bool
    {
        $token = request()->attributes->get('cli_token');

        if ($token instanceof CliToken) {
            // If the token is scoped to a specific project, check if the project matches.
            if ($token->project_id !== null) {
                return $token->project_id === $project->id;
            }

            // If the token is scoped to a specific team, check if the project belongs to that team.
            if ($token->team_id !== null) {
                return $token->team_id === $project->team_id;
            }
        }

        // If it's not a CliToken a user is required to determine project access
        // through team membership(s).
        if ($user === null) {
            return false;
        }

        if ($user->relationLoaded('teams')) {
            return $user->teams->contains('id', $project->team_id);
        }

        return $user->teams()->whereKey($project->team_id)->exists();
    }
}
