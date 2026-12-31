<?php

namespace App\Modules\Teams\Middleware;

use App\Models\Team;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTeamFromSlug
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $team = $request->route('team');

        // If team is already resolved via route model binding, verify membership
        if ($team instanceof Team) {
            return $this->verifyMembership($request, $team, $next);
        }

        // If team is a string (slug), resolve it
        if (is_string($team)) {
            $resolvedTeam = Team::where('slug', $team)->first();

            if (! $resolvedTeam) {
                abort(404, 'Team not found.');
            }

            // Replace route parameter with resolved team
            $request->route()->setParameter('team', $resolvedTeam);

            return $this->verifyMembership($request, $resolvedTeam, $next);
        }

        return $next($request);
    }

    /**
     * Verify that the authenticated user is a member of the team.
     *
     * @param  Closure(Request): (Response)  $next
     */
    private function verifyMembership(Request $request, Team $team, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        if (! $team->hasMember($user)) {
            abort(403, 'You are not a member of this team.');
        }

        return $next($request);
    }
}
