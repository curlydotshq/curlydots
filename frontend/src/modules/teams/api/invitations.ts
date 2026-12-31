import api from "../../../api"
import type {
  TeamInvitationDecisionResponse,
  TeamInvitationPendingResponse,
  TeamInvitationShowResponse,
} from "../types"

const fetchInvitation = async (uuid: string, token: string): Promise<TeamInvitationShowResponse> =>
  api.get(`api/invitations/${uuid}?token=${encodeURIComponent(token)}`).json<TeamInvitationShowResponse>()

const fetchPendingInvitation = async (): Promise<TeamInvitationPendingResponse> =>
  api.get("api/invitations/pending").json<TeamInvitationPendingResponse>()

const acceptInvitation = async (uuid: string, token: string): Promise<TeamInvitationDecisionResponse> =>
  api
    .post(`api/invitations/${uuid}/accept`, {
      json: {
        token,
      },
    })
    .json<TeamInvitationDecisionResponse>()

const denyInvitation = async (uuid: string, token: string): Promise<TeamInvitationDecisionResponse> =>
  api
    .post(`api/invitations/${uuid}/deny`, {
      json: {
        token,
      },
    })
    .json<TeamInvitationDecisionResponse>()

export { acceptInvitation, denyInvitation, fetchInvitation, fetchPendingInvitation }
