<?php

namespace App\Modules\Teams\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Teams\Data\TeamData;
use App\Modules\Teams\Data\TeamDeletionReadinessData;
use App\Modules\Teams\Data\TeamMessageResponseData;
use App\Modules\Teams\Data\TeamsIndexResponseData;
use App\Modules\Teams\Data\TeamStoreResponseData;
use App\Modules\Teams\Data\TeamUpdateResponseData;
use App\Modules\Teams\Requests\DestroyTeamRequest;
use App\Modules\Teams\Requests\StoreTeamRequest;
use App\Modules\Teams\Requests\UpdateTeamRequest;
use App\Modules\Teams\Services\TeamDeletionGuard;
use App\Modules\Teams\Services\TeamDeletionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApiTeamController extends Controller
{
    /**
     * Return the authenticated user's teams as JSON.
     */
    public function index(Request $request): TeamsIndexResponseData
    {
        $teams = $request->user()
            ->teams()
            ->withPivot('role')
            ->orderBy('name')
            ->get();

        $teamData = $teams
            ->map(static fn (Team $team): TeamData => TeamData::fromModel($team))
            ->all();

        return new TeamsIndexResponseData(
            data: $teamData,
        );
    }

    /**
     * Store a newly created team via API.
     */
    public function store(StoreTeamRequest $request): TeamStoreResponseData
    {
        $validated = $request->validated();

        // Generate unique slug
        $slug = $this->generateUniqueSlug($validated['name']);

        $team = DB::transaction(function () use ($request, $validated, $slug): Team {
            $team = Team::create([
                'name' => $validated['name'],
                'slug' => $slug,
            ]);
            $team->users()->attach($request->user()->id, ['role' => 'owner']);
            if (config('billing.enabled')) {
                app(CreditLedger::class)->grantStarterCredit($team);
            }

            return $team;
        }, 3);

        // Reload team with pivot for resource transformation
        $team = $request->user()
            ->teams()
            ->withPivot('role')
            ->where('teams.id', $team->id)
            ->firstOrFail();

        return new TeamStoreResponseData(
            data: TeamData::fromModel($team),
            message: 'Team created successfully.',
        );
    }

    /**
     * Rename the team. Its slug stays, because URLs, the CLI and scripts refer to it.
     */
    public function update(UpdateTeamRequest $request, Team $team): TeamUpdateResponseData
    {
        $team->update(['name' => $request->validated('name')]);

        $team = $request->user()
            ->teams()
            ->withPivot('role')
            ->where('teams.id', $team->id)
            ->firstOrFail();

        return new TeamUpdateResponseData(
            data: TeamData::fromModel($team),
            message: 'Team renamed successfully.',
        );
    }

    /**
     * Tell the owner what still keeps the team from being deleted.
     */
    public function deletionReadiness(Team $team, TeamDeletionGuard $guard): TeamDeletionReadinessData
    {
        return TeamDeletionReadinessData::fromBlockers($guard->blockers($team));
    }

    /**
     * Permanently delete the team with all of its projects.
     */
    public function destroy(DestroyTeamRequest $request, Team $team, TeamDeletionService $deletion): TeamMessageResponseData
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{expected_team_id: string, confirm_name: string} $validated */
        $validated = $request->validated();

        $deletion->delete($team, $user, $request, $validated['expected_team_id'], $validated['confirm_name']);

        return new TeamMessageResponseData('Team deleted successfully.');
    }

    /**
     * Generate a unique slug from the given name.
     */
    private function generateUniqueSlug(string $name): string
    {
        $baseSlug = Str::slug($name);
        $slug = $baseSlug;

        while (Team::where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.Str::lower(Str::random(6));
        }

        return $slug;
    }
}
