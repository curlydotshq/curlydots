import ky, { isHTTPError } from "ky"
import type { HTTPError, KyInstance } from "ky"

/**
 * Read a cookie value by name.
 */
const getCookie = (name: string): string | null => {
  const match = new RegExp(String.raw`(?:^|;\s*)${name}=(?<value>[^;]*)`).exec(document.cookie)
  return match?.groups?.value ? decodeURIComponent(match.groups.value) : null
}

const apiBaseUrl = import.meta.env.VITE_API_BASE_URL

/**
 * Absolute backend URL for full page navigations, such as an OAuth redirect.
 */
const backendUrl = (path: string): string => `${(apiBaseUrl ?? "").replace(/\/$/, "")}/${path}`

const api: KyInstance = ky.create({
  // Backend API URL from environment variable
  prefix: apiBaseUrl,
  // Include cookies for Laravel Sanctum session-based authentication
  credentials: "include",
  headers: {
    Accept: "application/json",
  },
  hooks: {
    beforeRequest: [
      ({ request }) => {
        const token = getCookie("XSRF-TOKEN")
        if (token) {
          request.headers.set("X-XSRF-TOKEN", token)
        }
      },
    ],
  },
})

interface ApiErrorBody {
  message?: string
  reason?: string
  errors?: Record<string, string[]>
}

const isApiError = (error: unknown): error is HTTPError<ApiErrorBody> & { data?: ApiErrorBody } =>
  isHTTPError(error) && (error.data === undefined || (typeof error.data === "object" && error.data !== null))

export type { ApiErrorBody }
export { backendUrl, isApiError }
export default api
