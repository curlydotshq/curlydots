import { defineStore } from "pinia"

import { trackStep } from "../../../analytics"
import api from "../../../api"
import {
  deleteProject as deleteProjectRequest,
  renameProject as renameProjectRequest,
} from "../api/projects"
import type { DeleteProjectPayload, RenameProjectPayload } from "../api/projects"
import { readProjects, selectedSlug, writeSelection } from "../../teams/logic/selection"
import type { Project, ProjectSettings, ProjectsState } from "../types"

interface ProjectsApiResponse {
  data: Project[]
}

interface CreateProjectResponse {
  data: Project
  message: string
}

const useProjectsStore = defineStore("projects", {
  state: (): ProjectsState => ({
    projects: [],
    requestId: 0,
    teamSlug: undefined,
    lastProjectByTeam: readProjects(),
    currentProjectSlug: undefined,
    isLoading: false,
    error: undefined,
  }),

  getters: {
    currentProject(): Project | undefined {
      return this.projects.find((project) => project.slug === this.currentProjectSlug) ?? undefined
    },
    hasProjects(): boolean {
      return this.projects.length > 0
    },
    firstProjectSlug(): string | undefined {
      return this.projects[0]?.slug
    },
    effectiveProjectSlug(): string | undefined {
      return this.currentProjectSlug ?? this.firstProjectSlug
    },
  },

  actions: {
    /**
     * Fetch projects for a team from the API.
     */
    async fetchProjects(teamSlug: string): Promise<void> {
      const id = ++this.requestId
      if (this.teamSlug !== teamSlug) {
        this.teamSlug = teamSlug
        this.projects = []
        this.currentProjectSlug = undefined
      }
      this.isLoading = true
      this.error = undefined

      try {
        const response = await api.get(`api/teams/${teamSlug}/projects`).json<ProjectsApiResponse>()
        if (id !== this.requestId) {
          return
        }
        this.projects = response.data
        this.syncFromRoute(null)
      } catch (error) {
        if (id !== this.requestId) {
          return
        }
        this.error = "Failed to load projects"
        console.error("Failed to fetch projects:", error)
      } finally {
        if (id === this.requestId) {
          this.isLoading = false
        }
      }
    },

    /**
     * Create a new project in a team.
     */
    async createProject(teamSlug: string, name: string, settings: ProjectSettings): Promise<Project> {
      const response = await api
        .post(`api/teams/${teamSlug}/projects`, {
          json: {
            name,
            settings,
          },
        })
        .json<CreateProjectResponse>()
      trackStep("Created project")
      if (teamSlug !== this.teamSlug) {
        return response.data
      }
      this.requestId++
      this.projects.push(response.data)
      // Sort projects by name
      this.projects.sort((firstProject, secondProject) => firstProject.name.localeCompare(secondProject.name))
      return response.data
    },

    /**
     * Rename an existing project while keeping its slug immutable.
     */
    async renameProject(teamSlug: string, projectSlug: string, payload: RenameProjectPayload): Promise<Project> {
      const response = await renameProjectRequest(teamSlug, projectSlug, payload)
      if (teamSlug !== this.teamSlug) {
        return response.data
      }
      this.requestId++
      const index = this.projects.findIndex((project) => project.slug === projectSlug)
      if (index !== -1) {
        this.projects.splice(index, 1, response.data)
        this.projects.sort((firstProject, secondProject) => firstProject.name.localeCompare(secondProject.name))
      }
      return response.data
    },

    /**
     * Permanently delete a project and remove it from local team state.
     */
    async deleteProject(teamSlug: string, projectSlug: string, payload: DeleteProjectPayload): Promise<void> {
      await deleteProjectRequest(teamSlug, projectSlug, payload)
      if (this.lastProjectByTeam[teamSlug] === projectSlug) {
        delete this.lastProjectByTeam[teamSlug]
        writeSelection("lastProjectByTeam", JSON.stringify(this.lastProjectByTeam))
      }
      if (teamSlug !== this.teamSlug) {
        return
      }
      this.requestId++
      this.projects = this.projects.filter((project) => project.slug !== projectSlug)
      if (this.currentProjectSlug === projectSlug) {
        this.currentProjectSlug = undefined
      }
    },

    /**
     * Drop everything remembered about a team the user left or deleted.
     */
    forgetTeam(teamSlug: string): void {
      if (teamSlug in this.lastProjectByTeam) {
        delete this.lastProjectByTeam[teamSlug]
        writeSelection("lastProjectByTeam", JSON.stringify(this.lastProjectByTeam))
      }
      if (teamSlug === this.teamSlug) {
        this.requestId++
        this.teamSlug = undefined
        this.projects = []
        this.currentProjectSlug = undefined
        this.isLoading = false
        this.error = undefined
      }
    },

    clearProjects(): void {
      this.requestId++
      this.teamSlug = undefined
      this.projects = []
      this.currentProjectSlug = undefined
      this.isLoading = false
      this.error = undefined
      this.lastProjectByTeam = {}
      writeSelection("lastProjectByTeam")
    },

    syncFromRoute(slug: string | null): void {
      const team = this.teamSlug
      const raw = team ? this.lastProjectByTeam[team] : undefined
      const remembered = typeof raw === "string" ? raw : undefined
      this.currentProjectSlug = selectedSlug(this.projects, slug, this.currentProjectSlug, remembered)
      if (!team) {
        return
      }
      if (slug && slug === this.currentProjectSlug) {
        this.lastProjectByTeam[team] = slug
      } else if (remembered && !this.projects.some((project) => project.slug === remembered)) {
        delete this.lastProjectByTeam[team]
      } else {
        return
      }
      writeSelection("lastProjectByTeam", JSON.stringify(this.lastProjectByTeam))
    },
  },
})

export default useProjectsStore
