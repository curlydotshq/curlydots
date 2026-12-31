<?php

namespace App\Modules\Teams\Services;

use App\Enums\CliTokenActivityEvent;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\CliAuth\Services\CliTokenActivityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Ends the CLI and API access to a team when a person leaves it or the team is deleted.
 */
class TeamAccessRevoker
{
    /**
     * End a person's membership and deactivate the tokens they created for the team.
     */
    public function removeMember(Request $request, Team $team, User $member): void
    {
        DB::transaction(function () use ($request, $team, $member): void {
            $team->users()->detach($member->id);

            CliToken::query()
                ->where('user_id', $member->id)
                ->whereNull('deactivated_at')
                ->where(fn ($query) => $query
                    ->where('team_id', $team->id)
                    ->orWhereHas('project', fn ($project) => $project->where('team_id', $team->id)))
                ->with('pairingSession')
                ->get()
                ->each(function (CliToken $token) use ($request): void {
                    $token->update(['deactivated_at' => now()]);
                    CliTokenActivityService::log($request, $token, CliTokenActivityEvent::Deactivated);
                });
        });
    }

    /**
     * Delete the team-wide tokens and pairings; project deletion takes care of the others.
     */
    public function deleteForTeam(Request $request, Team $team): void
    {
        CliToken::query()
            ->where('team_id', $team->id)
            ->with('pairingSession')
            ->get()
            ->each(function (CliToken $token) use ($request): void {
                CliTokenActivityService::log($request, $token, CliTokenActivityEvent::Deleted, [
                    'secret_suffix' => $token->secret_suffix,
                    'reason' => 'team_deleted',
                ]);
                $token->delete();
            });

        $pairings = CliPairingSession::query()->where('team_id', $team->id);
        CliToken::query()
            ->whereIn('issued_via_pairing_id', (clone $pairings)->select('id'))
            ->update(['issued_via_pairing_id' => null]);
        $pairings->delete();
    }
}
