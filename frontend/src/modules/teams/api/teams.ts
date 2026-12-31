import api from "../../../api"
import type { TeamData } from "../../../types/generated"

interface TeamUpdateResponse {
  data: TeamData
  message: string
}

interface TeamMessageResponse {
  message: string
}

interface TeamDeletionBlocker {
  code: string
  message: string
  page: string | null
}

interface TeamDeletionReadiness {
  can_delete: boolean
  blockers: TeamDeletionBlocker[]
}

interface DeleteTeamPayload {
  expectedTeamId: string
  confirmName: string
}

/** Deleting a large team, or waiting for an export of it to end, takes longer than a usual request. */
const DELETE_TIMEOUT_MS = 120_000

const renameTeam = async (teamSlug: string, name: string): Promise<TeamUpdateResponse> =>
  api.patch(`api/teams/${teamSlug}`, { json: { name } }).json<TeamUpdateResponse>()

const leaveTeam = async (teamSlug: string): Promise<TeamMessageResponse> =>
  api.post(`api/teams/${teamSlug}/leave`).json<TeamMessageResponse>()

const fetchTeamDeletionReadiness = async (teamSlug: string, signal?: AbortSignal): Promise<TeamDeletionReadiness> =>
  api.get(`api/teams/${teamSlug}/deletion-readiness`, { signal, timeout: 30_000 }).json<TeamDeletionReadiness>()

const deleteTeam = async (teamSlug: string, payload: DeleteTeamPayload): Promise<TeamMessageResponse> =>
  api
    .delete(`api/teams/${teamSlug}`, {
      retry: 0,
      timeout: DELETE_TIMEOUT_MS,
      json: {
        expected_team_id: payload.expectedTeamId,
        confirm_name: payload.confirmName,
      },
    })
    .json<TeamMessageResponse>()

export type { DeleteTeamPayload, TeamDeletionBlocker, TeamDeletionReadiness }
export { deleteTeam, fetchTeamDeletionReadiness, leaveTeam, renameTeam }
