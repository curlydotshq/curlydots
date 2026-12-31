import api from "../../../api"
import type { Project } from "../types"

interface ProjectUpdateResponse {
  data: Project
  message: string
}

interface ProjectDestroyResponse {
  message: string
}

interface RenameProjectPayload {
  name: string
  expectedProjectId?: string
}

interface DeleteProjectPayload {
  expectedProjectId: string
  confirmName: string
}

const renameProject = async (
  teamSlug: string,
  projectSlug: string,
  payload: RenameProjectPayload,
): Promise<ProjectUpdateResponse> =>
  api
    .patch(`api/teams/${teamSlug}/projects/${projectSlug}`, {
      json: {
        name: payload.name,
        ...(payload.expectedProjectId ? { expected_project_id: payload.expectedProjectId } : {}),
      },
    })
    .json<ProjectUpdateResponse>()

const deleteProject = async (
  teamSlug: string,
  projectSlug: string,
  payload: DeleteProjectPayload,
): Promise<ProjectDestroyResponse> =>
  api
    .delete(`api/teams/${teamSlug}/projects/${projectSlug}`, {
      retry: 0,
      json: {
        expected_project_id: payload.expectedProjectId,
        confirm_name: payload.confirmName,
      },
    })
    .json<ProjectDestroyResponse>()

export type { DeleteProjectPayload, ProjectDestroyResponse, ProjectUpdateResponse, RenameProjectPayload }
export { deleteProject, renameProject }
