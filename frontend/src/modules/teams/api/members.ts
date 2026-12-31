import api from "../../../api"
import type {
  TeamInvitationDeleteResponse,
  TeamMemberRemoveResponse,
  TeamMemberUpdateRoleResponse,
  TeamMembersResponse,
  TeamInvitationStoreResponse,
} from "../types"

interface StoreInvitationPayload {
  email: string
  role: "admin" | "member"
}

interface UpdateMemberRolePayload {
  role: "admin" | "member"
}

const fetchMembers = async (teamSlug: string): Promise<TeamMembersResponse> =>
  api.get(`api/teams/${teamSlug}/members`).json<TeamMembersResponse>()

const storeInvitation = async (
  teamSlug: string,
  payload: StoreInvitationPayload,
): Promise<TeamInvitationStoreResponse> =>
  api
    .post(`api/teams/${teamSlug}/members/invitations`, {
      json: payload,
    })
    .json<TeamInvitationStoreResponse>()

const resendInvitation = async (teamSlug: string, invitationUuid: string): Promise<TeamInvitationStoreResponse> =>
  api.post(`api/teams/${teamSlug}/members/invitations/${invitationUuid}/resend`).json<TeamInvitationStoreResponse>()

const deleteInvitation = async (teamSlug: string, invitationUuid: string): Promise<TeamInvitationDeleteResponse> =>
  api.delete(`api/teams/${teamSlug}/members/invitations/${invitationUuid}`).json<TeamInvitationDeleteResponse>()

const removeMember = async (teamSlug: string, memberId: string): Promise<TeamMemberRemoveResponse> =>
  api.delete(`api/teams/${teamSlug}/members/${memberId}`).json<TeamMemberRemoveResponse>()

const updateMemberRole = async (
  teamSlug: string,
  memberId: string,
  payload: UpdateMemberRolePayload,
): Promise<TeamMemberUpdateRoleResponse> =>
  api
    .patch(`api/teams/${teamSlug}/members/${memberId}/role`, {
      json: payload,
    })
    .json<TeamMemberUpdateRoleResponse>()

export type { StoreInvitationPayload, UpdateMemberRolePayload }
export { fetchMembers, storeInvitation, resendInvitation, deleteInvitation, removeMember, updateMemberRole }
