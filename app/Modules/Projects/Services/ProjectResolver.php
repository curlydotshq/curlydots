<?php

namespace App\Modules\Projects\Services;

use App\Models\Project;
use App\Models\User;

class ProjectResolver
{
    public function byId(User $user, string $projectId): Project
    {
        return $user->accessibleProjects()->where('projects.public_id', $projectId)->firstOrFail();
    }

    public function bySlugs(User $user, string $teamSlug, string $projectSlug): Project
    {
        return $user->accessibleProjects()->where('projects.slug', $projectSlug)
            ->whereRelation('team', 'slug', $teamSlug)->firstOrFail();
    }
}
