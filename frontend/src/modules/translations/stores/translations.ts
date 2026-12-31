import { defineStore } from "pinia"

import api from "../../../api"
import type { PaginationMeta, Project, TranslationKey, TranslationsFilters, TranslationsState } from "../types"
import type { TranslationQaCountsData } from "../../../types/generated"
import type { QaSeverity } from "../logic/qa"

interface TranslationsApiResponse {
  data: TranslationKey[]
  meta: PaginationMeta
  filters: TranslationsFilters
  project: Project
  qa: TranslationQaCountsData
  ai_paused_reason?: string | null
}

const useTranslationsStore = defineStore("translations", {
  state: (): TranslationsState => ({
    requestId: 0,
    keys: [],
    project: null,
    meta: null,
    filters: {
      search: null,
      missing_only: false,
      qa: null,
      sort: "key_asc",
    },
    qa: null,
    aiPausedReason: null,
    isLoading: false,
    error: null,
  }),

  actions: {
    /**
     * Fetch translation keys for a project from the API.
     */
    async fetchTranslations(
      teamSlug: string,
      projectSlug: string,
      options: {
        page?: number
        search?: string
        missingOnly?: boolean
        qa?: QaSeverity
        sort?: "key_asc" | "key_desc"
      } = {},
    ): Promise<void> {
      const id = ++this.requestId
      this.isLoading = true
      this.error = null

      try {
        const searchParams = new URLSearchParams()
        if (options.page && options.page > 1) {
          searchParams.set("page", options.page.toString())
        }
        if (options.search) {
          searchParams.set("search", options.search)
        }
        if (options.missingOnly) {
          searchParams.set("missing_only", "1")
        }
        if (options.qa) {
          searchParams.set("qa", options.qa)
        }
        if (options.sort) {
          searchParams.set("sort", options.sort)
        }

        const queryString = searchParams.toString()
        const url = `api/teams/${teamSlug}/projects/${projectSlug}/translations${queryString ? `?${queryString}` : ""}`

        const response = await api.get(url).json<TranslationsApiResponse>()

        if (id !== this.requestId) {
          return
        }
        this.keys = response.data
        this.meta = response.meta
        this.filters = response.filters
        this.project = response.project
        this.qa = response.qa
        this.aiPausedReason = response.ai_paused_reason ?? null
      } catch (error) {
        if (id !== this.requestId) {
          return
        }
        this.error = "Failed to load translation keys"
        console.error("Failed to fetch translations:", error)
      } finally {
        if (id === this.requestId) {
          this.isLoading = false
        }
      }
    },

    /**
     * Clear all translation state.
     */
    clearTranslations(): void {
      this.requestId++
      this.isLoading = false
      this.keys = []
      this.project = null
      this.meta = null
      this.filters = {
        search: null,
        missing_only: false,
        qa: null,
        sort: "key_asc",
      }
      this.qa = null
      this.aiPausedReason = null
      this.error = null
    },
  },
})

export default useTranslationsStore
