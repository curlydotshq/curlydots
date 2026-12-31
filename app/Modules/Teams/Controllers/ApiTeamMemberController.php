<?php

namespace App\Modules\Teams\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Data\TeamInvitationData;
use App\Modules\Teams\Data\TeamMemberData;
use App\Modules\Teams\Data\TeamMemberRemoveResponseData;
use App\Modules\Teams\Data\TeamMessageResponseData;
use App\Modules\Teams\Data\TeamMemberUpdateRoleResponseData;
use App\Modules\Teams\Data\TeamMembersIndexResponseData;
use App\Modules\Teams\Requests\UpdateTeamMemberRoleRequest;
use App\Modules\Teams\Services\TeamAccessRevoker;
use Illuminate\Http\Request;

class ApiTeamMemberController extends Controller
{
    /**
     * Return team members and pending invitations.
     */
    public function index(Team $team): TeamMembersIndexResponseData
    {
        $members = $team->users()
            ->withPivot('role', 'created_at')
            ->orderBy('name')
            ->get();

        $invitations = $team->invitations()
            ->where('expires_at', '>', now())
            ->with('inviter')
            ->orderByDesc('created_at')
            ->get();

        return new TeamMembersIndexResponseData([
            'members' => TeamMemberData::collect($members)->toArray(),
            'invitations' => TeamInvitationData::collect($invitations)->toArray(),
        ]);
    }

    /**
     * Remove a team member and deactivate the CLI and API tokens they created for the team.
     */
    public function destroy(Request $request, Team $team, User $member, TeamAccessRevoker $access): TeamMemberRemoveResponseData
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            abort(401, 'Unauthenticated.');
        }

        if ($user->id === $member->id) {
            abort(403, 'You cannot remove yourself from the team.');
        }

        if (! $this->canManageMembers($team, $user)) {
            abort(403, 'You are not allowed to remove team members.');
        }

        if (! $team->hasMember($member)) {
            abort(404, 'Member not found.');
        }

        if ($this->memberRole($team, $member) === 'owner') {
            abort(403, 'You cannot remove a team owner.');
        }

        $access->removeMember($request, $team, $member);

        return new TeamMemberRemoveResponseData(
            data: ['member_id' => (string) $member->public_id],
            message: 'Member removed.',
        );
    }

    /**
     * End the signed-in user's own membership. The owner stays, because a team without
     * an owner could no longer be managed, paid for or deleted.
     */
    public function leave(Request $request, Team $team, TeamAccessRevoker $access): TeamMessageResponseData
    {
        /** @var User $user */
        $user = $request->user();

        abort_if($team->isOwnedBy($user), 409, 'The owner cannot leave the team. Delete the team instead if it is no longer needed.');

        $access->removeMember($request, $team, $user);

        return new TeamMessageResponseData('You left the team.');
    }

    /**
     * Update the role for an existing team member.
     */
    public function updateRole(
        Request $request,
        Team $team,
        User $member,
        UpdateTeamMemberRoleRequest $updateTeamMemberRoleRequest,
    ): TeamMemberUpdateRoleResponseData {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            abort(401, 'Unauthenticated.');
        }

        if ($user->id === $member->id) {
            abort(403, 'You cannot update your own membership level.');
        }

        if (! $this->canManageMembers($team, $user)) {
            abort(403, 'You are not allowed to update team members.');
        }

        if (! $team->hasMember($member)) {
            abort(404, 'Member not found.');
        }

        $currentRole = $this->memberRole($team, $member);

        if ($currentRole === 'owner') {
            abort(403, 'You cannot change the role for a team owner.');
        }

        $validated = $updateTeamMemberRoleRequest->validated();
        $team->users()->updateExistingPivot($member->id, ['role' => $validated['role']]);

        $updatedMember = $team->users()
            ->withPivot('role', 'created_at')
            ->where('users.id', $member->id)
            ->firstOrFail();

        return new TeamMemberUpdateRoleResponseData(
            data: TeamMemberData::fromModel($updatedMember),
            message: 'Member role updated.',
        );
    }

    protected function canManageMembers(Team $team, User $user): bool
    {
        return $team->users()
            ->where('users.id', $user->id)
            ->wherePivotIn('role', ['owner', 'admin'])
            ->exists();
    }

    protected function memberRole(Team $team, User $member): string
    {
        return (string) $team->users()
            ->where('users.id', $member->id)
            ->value('team_user.role');
    }
}
