import type { TeamData } from "../../types/generated"

type Team = TeamData

interface TeamMember {
  id: string
  name: string
  email: string
  role: "owner" | "admin" | "member"
  joined_at: string
}

interface TeamInvitation {
  id: string
  uuid: string
  email: string
  role: "admin" | "member"
  invited_by: string
  invited_at: string
}

interface TeamMembersResponse {
  data: {
    members: TeamMember[]
    invitations: TeamInvitation[]
  }
}

interface TeamMemberRemoveResponse {
  data: {
    member_id: string
  }
  message: string
}

interface TeamMemberUpdateRoleResponse {
  data: TeamMember
  message: string
}

interface TeamInvitationTeam {
  id: string
  name: string
  slug: string
}

interface TeamInvitationInviter {
  id: string
  name: string
  email: string
}

interface TeamInvitationDetail {
  id: string
  uuid: string
  email: string
  role: "admin" | "member"
  token: string
  team: TeamInvitationTeam
  inviter: TeamInvitationInviter
}

interface TeamInvitationPendingResponse {
  data: TeamInvitationDetail | null
}

interface TeamInvitationShowResponse {
  data: TeamInvitationDetail
}

interface TeamInvitationDecisionResponse {
  data: {
    team_slug: string
  } | null
  message: string
}

interface TeamInvitationStoreResponse {
  data: TeamInvitation
  message: string
}

interface TeamInvitationDeleteResponse {
  data: {
    invitation_id: string
  }
  message: string
}

export type {
  Team,
  TeamInvitation,
  TeamInvitationDecisionResponse,
  TeamInvitationDeleteResponse,
  TeamInvitationDetail,
  TeamInvitationInviter,
  TeamInvitationPendingResponse,
  TeamInvitationShowResponse,
  TeamInvitationStoreResponse,
  TeamInvitationTeam,
  TeamMember,
  TeamMemberRemoveResponse,
  TeamMemberUpdateRoleResponse,
  TeamMembersResponse,
}
