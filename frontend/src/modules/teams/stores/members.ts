import { defineStore } from "pinia"

import {
  deleteInvitation,
  fetchMembers,
  removeMember,
  resendInvitation,
  storeInvitation,
  updateMemberRole,
} from "../api/members"
import type { StoreInvitationPayload, UpdateMemberRolePayload } from "../api/members"
import type { TeamInvitation, TeamMember } from "../types"

interface MembersState {
  requestId: number
  members: TeamMember[]
  invitations: TeamInvitation[]
  isLoading: boolean
  error: string | undefined
}

const useMembersStore = defineStore("team-members", {
  state: (): MembersState => ({
    requestId: 0,
    members: [],
    invitations: [],
    isLoading: false,
    error: undefined,
  }),

  actions: {
    async fetchMembers(teamSlug: string): Promise<void> {
      const id = ++this.requestId
      this.members = []
      this.invitations = []
      this.isLoading = true
      this.error = undefined

      try {
        const response = await fetchMembers(teamSlug)
        if (id !== this.requestId) {
          return
        }
        this.members = response.data.members
        this.invitations = response.data.invitations
      } catch (error) {
        if (id !== this.requestId) {
          return
        }
        this.error = "Failed to load team members"
        console.error("Failed to fetch team members:", error)
      } finally {
        if (id === this.requestId) {
          this.isLoading = false
        }
      }
    },

    async inviteMember(teamSlug: string, payload: StoreInvitationPayload): Promise<TeamInvitation> {
      const response = await storeInvitation(teamSlug, payload)
      this.invitations = [
        response.data,
        ...this.invitations,
      ]
      return response.data
    },

    async resendInvitation(teamSlug: string, invitationUuid: string): Promise<TeamInvitation> {
      const response = await resendInvitation(teamSlug, invitationUuid)
      const index = this.invitations.findIndex((invitation) => invitation.uuid === invitationUuid)
      if (index !== -1) {
        this.invitations.splice(index, 1, response.data)
      }
      return response.data
    },

    async deleteInvitation(teamSlug: string, invitationUuid: string): Promise<string> {
      const response = await deleteInvitation(teamSlug, invitationUuid)
      this.invitations = this.invitations.filter((invitation) => invitation.uuid !== invitationUuid)
      return response.message
    },

    async removeMember(teamSlug: string, memberId: string): Promise<string> {
      const response = await removeMember(teamSlug, memberId)
      this.members = this.members.filter((member) => member.id !== memberId)
      return response.message
    },

    async updateMemberRole(teamSlug: string, memberId: string, payload: UpdateMemberRolePayload): Promise<string> {
      const response = await updateMemberRole(teamSlug, memberId, payload)
      const index = this.members.findIndex((member) => member.id === memberId)

      if (index !== -1) {
        this.members.splice(index, 1, response.data)
      }

      return response.message
    },

    clear(): void {
      this.requestId++
      this.members = []
      this.invitations = []
      this.error = undefined
      this.isLoading = false
    },
  },
})

export default useMembersStore
