<?php

namespace App\Modules\Teams\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Data\TeamInvitationData;
use App\Modules\Teams\Data\TeamInvitationDecisionData;
use App\Modules\Teams\Data\TeamInvitationDecisionResponseData;
use App\Modules\Teams\Data\TeamInvitationDeleteResponseData;
use App\Modules\Teams\Data\TeamInvitationDetailData;
use App\Modules\Teams\Data\TeamInvitationPendingResponseData;
use App\Modules\Teams\Data\TeamInvitationResendResponseData;
use App\Modules\Teams\Data\TeamInvitationShowResponseData;
use App\Modules\Teams\Data\TeamInvitationStoreResponseData;
use App\Modules\Teams\Models\TeamInvitation;
use App\Modules\Teams\Requests\StoreTeamInvitationRequest;
use App\Modules\Teams\Requests\TeamInvitationTokenRequest;
use App\Modules\Teams\Services\TeamInvitationService;
use Illuminate\Http\Request;

class ApiTeamInvitationController extends Controller
{
    public function show(TeamInvitation $invitation, TeamInvitationTokenRequest $request, TeamInvitationService $service): TeamInvitationShowResponseData
    {
        $validated = $request->validated();
        $token = (string) $validated['token'];

        $invitation = $service->findValidInvitation($invitation->uuid, $token);
        $service->rememberForSignup($invitation);
        $invitation->loadMissing(['team', 'inviter']);

        return new TeamInvitationShowResponseData(
            data: TeamInvitationDetailData::fromModel($invitation, $token),
        );
    }

    public function pending(Request $request, TeamInvitationService $service): TeamInvitationPendingResponseData
    {
        /** @var User $user */
        $user = $request->user();

        $invitation = $service->nextPendingInvitationForUser($user);

        if ($invitation === null) {
            return new TeamInvitationPendingResponseData(
                data: null,
            );
        }

        $token = $service->refreshInvitationToken($invitation);
        $invitation->loadMissing(['team', 'inviter']);

        return new TeamInvitationPendingResponseData(
            data: TeamInvitationDetailData::fromModel($invitation, $token),
        );
    }

    public function store(Team $team, StoreTeamInvitationRequest $request, TeamInvitationService $service): TeamInvitationStoreResponseData
    {
        $validated = $request->validated();

        /** @var User $user */
        $user = $request->user();

        $invitation = $service->createInvitation(
            team: $team,
            inviter: $user,
            email: $validated['email'],
            role: $validated['role'],
        );

        $invitation->loadMissing('inviter');

        return new TeamInvitationStoreResponseData(
            data: TeamInvitationData::fromModel($invitation),
            message: 'Invitation sent successfully.',
        );
    }

    public function resend(Team $team, TeamInvitation $invitation, TeamInvitationService $service): TeamInvitationResendResponseData
    {
        if ($invitation->team_id !== $team->id) {
            abort(404);
        }

        $invitation = $service->resendInvitation($invitation);
        $invitation->loadMissing('inviter');

        return new TeamInvitationResendResponseData(
            data: TeamInvitationData::fromModel($invitation),
            message: 'Invitation resent successfully.',
        );
    }

    public function destroy(Request $request, Team $team, TeamInvitation $invitation): TeamInvitationDeleteResponseData
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            abort(401, 'Unauthenticated.');
        }

        if ($invitation->team_id !== $team->id) {
            abort(404, 'Invitation not found.');
        }

        if ($invitation->expires_at !== null && $invitation->expires_at->isPast()) {
            abort(404, 'Invitation not found.');
        }

        $isAdmin = $team->users()
            ->where('users.id', $user->id)
            ->wherePivotIn('role', ['owner', 'admin'])
            ->exists();

        if (! $isAdmin) {
            abort(403, 'You are not allowed to delete invitations.');
        }

        $invitation->delete();

        return new TeamInvitationDeleteResponseData(
            data: ['invitation_id' => (string) $invitation->id],
            message: 'Invitation deleted.',
        );
    }

    public function accept(TeamInvitation $invitation, TeamInvitationTokenRequest $request, TeamInvitationService $service): TeamInvitationDecisionResponseData
    {
        $validated = $request->validated();
        $invitation = $service->findValidInvitation($invitation->uuid, $validated['token']);

        /** @var User $user */
        $user = $request->user();

        if (mb_strtolower($user->email) !== mb_strtolower($invitation->email)) {
            abort(403, 'This invitation belongs to a different email address.');
        }

        $invitation->team->users()->syncWithoutDetaching([
            $user->id => ['role' => $invitation->role],
        ]);

        $teamSlug = $invitation->team->slug;
        $invitation->delete();

        return new TeamInvitationDecisionResponseData(
            data: new TeamInvitationDecisionData(team_slug: $teamSlug),
            message: 'Invitation accepted.',
        );
    }

    public function deny(TeamInvitation $invitation, TeamInvitationTokenRequest $request, TeamInvitationService $service): TeamInvitationDecisionResponseData
    {
        $validated = $request->validated();
        $invitation = $service->findValidInvitation($invitation->uuid, $validated['token']);

        /** @var User $user */
        $user = $request->user();

        if (mb_strtolower($user->email) !== mb_strtolower($invitation->email)) {
            abort(403, 'This invitation belongs to a different email address.');
        }

        $invitation->delete();

        return new TeamInvitationDecisionResponseData(
            data: null,
            message: 'Invitation declined.',
        );
    }
}
