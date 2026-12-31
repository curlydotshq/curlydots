import { defineStore } from "pinia"

import api from "../../../api"
import type { TeamData } from "../../../types/generated"
import { renameTeam as renameTeamRequest } from "../api/teams"
import { readSelection, selectedSlug, writeSelection } from "../logic/selection"

interface TeamsState {
  loaded: boolean
  requestId: number
  teams: TeamData[]
  currentTeamSlug: string | undefined
  isLoading: boolean
  error: string | undefined
}

interface TeamsApiResponse {
  data: TeamData[]
}

interface CreateTeamResponse {
  data: TeamData
  message: string
}

let inFlightTeamsFetch: Promise<void> | undefined

const useTeamsStore = defineStore("teams", {
  state: (): TeamsState => ({
    teams: [],
    loaded: false,
    requestId: 0,
    currentTeamSlug: undefined,
    isLoading: false,
    error: undefined,
  }),

  getters: {
    currentTeam(): TeamData | undefined {
      return this.teams.find((team) => team.slug === this.currentTeamSlug)
    },
    hasTeams(): boolean {
      return this.teams.length > 0
    },
    firstTeamSlug(): string | undefined {
      return this.teams[0]?.slug
    },
    effectiveTeamSlug(): string | undefined {
      return this.currentTeamSlug ?? this.firstTeamSlug
    },
  },

  actions: {
    /**
     * Fetch teams from the API.
     */
    async fetchTeams(): Promise<void> {
      if (this.isLoading && inFlightTeamsFetch) {
        return inFlightTeamsFetch
      }

      const id = ++this.requestId
      this.isLoading = true
      this.error = undefined

      const request = (async () => {
        try {
          const response = await api.get("api/teams").json<TeamsApiResponse>()
          if (id !== this.requestId) {
            return
          }
          this.teams = response.data
          this.loaded = true
          this.syncFromRoute(null)
        } catch (error) {
          if (id !== this.requestId) {
            return
          }
          this.error = "Failed to load teams"
          console.error("Failed to fetch teams:", error)
        } finally {
          if (id === this.requestId) {
            this.isLoading = false
            inFlightTeamsFetch = undefined
          }
        }
      })()

      inFlightTeamsFetch = request
      return request
    },

    syncFromRoute(slug: string | null): void {
      this.currentTeamSlug = selectedSlug(this.teams, slug, this.currentTeamSlug, readSelection("lastTeamSlug"))
      if (this.currentTeamSlug) {
        writeSelection("lastTeamSlug", this.currentTeamSlug)
      }
    },

    clearTeams(): void {
      this.requestId++
      inFlightTeamsFetch = undefined
      this.loaded = false
      this.isLoading = false
      this.teams = []
      this.currentTeamSlug = undefined
      this.error = undefined
      writeSelection("lastTeamSlug")
    },

    /**
     * Create a new team.
     */
    async createTeam(name: string): Promise<TeamData> {
      const response = await api
        .post("api/teams", {
          json: {
            name,
          },
        })
        .json<CreateTeamResponse>()
      this.teams.push(response.data)
      // Sort teams by name
      this.teams.sort((firstTeam, secondTeam) => firstTeam.name.localeCompare(secondTeam.name))
      return response.data
    },

    /**
     * Rename a team. Its slug stays.
     */
    async renameTeam(slug: string, name: string): Promise<TeamData> {
      const response = await renameTeamRequest(slug, name)
      this.dropPendingFetch()
      this.teams = this.teams
        .map((team) => (team.slug === slug ? response.data : team))
        .sort((firstTeam, secondTeam) => firstTeam.name.localeCompare(secondTeam.name))
      return response.data
    },

    /**
     * Drop a team the user left or deleted and select another one.
     */
    forgetTeam(slug: string): void {
      this.dropPendingFetch()
      this.teams = this.teams.filter((team) => team.slug !== slug)
      if (readSelection("lastTeamSlug") === slug) {
        writeSelection("lastTeamSlug")
      }
      this.syncFromRoute(null)
    },

    /**
     * Ignore a list requested before a change, which would undo it here.
     */
    dropPendingFetch(): void {
      this.requestId++
      inFlightTeamsFetch = undefined
      this.isLoading = false
    },
  },
})

export default useTeamsStore
