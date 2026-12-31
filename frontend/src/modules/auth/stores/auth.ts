import { defineStore } from "pinia"

import { trackStep } from "../../../analytics"
import api, { isApiError } from "../../../api"
import queryClient from "../../../queryClient"
import useProjectsStore from "../../projects"
import useTeamsStore from "../../teams"
import { fetchPendingInvitation } from "../../teams/api/invitations"
import type { TeamInvitationDetail } from "../../teams/types"
import { isSuperadminUser } from "../access"
import type User from "../types"

// Validation errors from Laravel 422 responses
type ValidationErrors = Record<string, string[]>

interface LoginPayload {
  email: string
  password: string
  remember?: boolean
  connectProvider?: boolean
}

interface RegisterPayload {
  name: string
  email: string
  password: string
  passwordConfirmation: string
}

interface ResetPasswordPayload {
  token: string
  email: string
  password: string
  passwordConfirmation: string
}

interface AuthState {
  user: User | null
  isLoading: boolean
  errors: ValidationErrors
  statusMessage: string | null
}

const useAuthStore = defineStore("auth", {
  state: (): AuthState => ({
    user: null,
    isLoading: false,
    errors: {},
    statusMessage: null,
  }),

  getters: {
    isAuthenticated: (state): boolean => state.user !== null,
    isSuperadmin: (state): boolean => isSuperadminUser(state.user),
  },

  actions: {
    /**
     * Initialize CSRF protection by fetching the CSRF cookie.
     * Must be called before any state-changing requests (login, register, etc.)
     */
    async initCsrf(): Promise<void> {
      await api.get("sanctum/csrf-cookie")
    },

    /**
     * Fetch the currently authenticated user from the API.
     * Sets user state if authenticated, clears it if not.
     */
    async fetchUser(): Promise<void> {
      const previousUserId = this.user?.id ?? null
      try {
        const user = await api.get("api/user").json<User>()
        if (previousUserId !== null && user.id !== previousUserId) {
          queryClient.clear()
        }
        this.user = user
      } catch {
        // User is not authenticated
        if (previousUserId !== null) {
          queryClient.clear()
        }
        this.user = null
      }
    },

    async checkPendingInvitation(): Promise<TeamInvitationDetail | null> {
      if (!this.isAuthenticated) {
        return null
      }

      try {
        const response = await fetchPendingInvitation()
        return response.data
      } catch (error) {
        console.warn("Failed to check pending invitation:", error)
        return null
      }
    },

    /**
     * Authenticate user with email and password.
     * Initializes CSRF, posts to /login, then fetches user data.
     * Resolves to true when a two-factor code is still required. With connectProvider,
     * the server also links the Google or GitHub account waiting for this password.
     */
    async login({ email, password, remember = false, connectProvider = false }: LoginPayload): Promise<boolean> {
      this.clearErrors()
      this.isLoading = true

      try {
        await this.initCsrf()
        const response = await api
          .post("login", {
            json: {
              email,
              password,
              remember,
              connect_provider: connectProvider,
            },
          })
          .json<{ two_factor: boolean }>()
        if (response.two_factor) {
          return true
        }
        await this.fetchUser()
        return false
      } catch (error) {
        this.handleError(error)
        throw error
      } finally {
        this.isLoading = false
      }
    },

    /**
     * Finish a sign-in with an authenticator code or a recovery code.
     */
    async completeTwoFactorChallenge(payload: { code: string } | { recovery_code: string }): Promise<void> {
      this.clearErrors()
      this.isLoading = true

      try {
        await this.initCsrf()
        await api.post("two-factor-challenge", {
          json: payload,
        })
        await this.fetchUser()
      } catch (error) {
        this.handleError(error)
        throw error
      } finally {
        this.isLoading = false
      }
    },

    /**
     * Register a new user account.
     * Initializes CSRF, posts to /register, then fetches user data.
     */
    async register(payload: RegisterPayload): Promise<void> {
      this.clearErrors()
      this.isLoading = true

      try {
        const { email, name, password, passwordConfirmation } = payload
        await this.initCsrf()
        await api.post("register", {
          json: {
            name,
            email,
            password,
            password_confirmation: passwordConfirmation,
          },
        })
        trackStep("Signed up with email")
        await this.fetchUser()
      } catch (error) {
        this.handleError(error)
        throw error
      } finally {
        this.isLoading = false
      }
    },

    /**
     * Log out the current user.
     * Posts to /logout and clears user state.
     */
    async logout(): Promise<void> {
      this.isLoading = true

      try {
        await this.initCsrf()
        await api.post("logout")
      } catch (error) {
        // Log but don't throw - user should be logged out regardless
        console.warn("Logout request failed:", error)
      } finally {
        this.user = null
        useTeamsStore().clearTeams()
        useProjectsStore().clearProjects()
        queryClient.clear()
        this.isLoading = false
      }
    },

    /**
     * Request a password reset email.
     * Initializes CSRF, posts to /forgot-password.
     */
    async forgotPassword(email: string): Promise<void> {
      this.clearErrors()
      this.isLoading = true

      try {
        await this.initCsrf()
        const response = await api
          .post("forgot-password", {
            json: {
              email,
            },
          })
          .json<{
            message?: string
            status?: string
          }>()
        this.statusMessage = response.message ?? response.status ?? null
      } catch (error) {
        this.handleError(error)
        throw error
      } finally {
        this.isLoading = false
      }
    },

    /**
     * Reset password with token from email.
     * Initializes CSRF, posts to /reset-password.
     */
    async resetPassword(payload: ResetPasswordPayload): Promise<void> {
      this.clearErrors()
      this.isLoading = true

      try {
        const { email, password, passwordConfirmation, token } = payload
        await this.initCsrf()
        const response = await api
          .post("reset-password", {
            json: {
              token,
              email,
              password,
              password_confirmation: passwordConfirmation,
            },
          })
          .json<{
            message?: string
            status?: string
          }>()
        this.statusMessage = response.message ?? response.status ?? null
      } catch (error) {
        this.handleError(error)
        throw error
      } finally {
        this.isLoading = false
      }
    },

    /**
     * Clear all errors and status messages.
     */
    clearErrors(): void {
      this.errors = {}
      this.statusMessage = null
    },

    /**
     * Handle API errors, extracting validation errors from 422 responses.
     */
    handleError(error: unknown): void {
      if (isApiError(error)) {
        if (error.response.status === 422) {
          const data = error.data ?? {}
          this.errors = data.errors || {}
          if (data.message && !data.errors) {
            this.errors = {
              message: [data.message],
            }
          }
        } else if (error.response.status === 429) {
          this.errors = {
            message: ["Too many attempts. Please try again later."],
          }
        }
      } else {
        this.errors = {
          message: ["Connection failed. Please check your internet."],
        }
      }
    },
  },
})

export default useAuthStore
