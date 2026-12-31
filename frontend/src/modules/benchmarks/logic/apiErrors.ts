import { isApiError } from "../../../api"

interface ApiErrorDetails {
  message: string
  fieldErrors: Record<string, string>
  isAbort: boolean
}

const isAbortError = (error: unknown): boolean =>
  error instanceof DOMException ? error.name === "AbortError" : error instanceof Error && error.name === "AbortError"

/**
 * Normalizes ky HTTP errors and Laravel validation payloads into displayable messages.
 */
const readApiError = async (error: unknown, fallback: string): Promise<ApiErrorDetails> => {
  if (isAbortError(error)) {
    return { message: "", fieldErrors: {}, isAbort: true }
  }

  if (!isApiError(error)) {
    return { message: fallback, fieldErrors: {}, isAbort: false }
  }

  const { response, data: payload } = error

  try {
    if (!payload) {
      return { message: `${fallback} (HTTP ${response.status})`, fieldErrors: {}, isAbort: false }
    }
    const fieldErrors: Record<string, string> = {}

    for (const [field, messages] of Object.entries(payload.errors ?? {})) {
      const [firstMessage] = messages
      fieldErrors[field] = firstMessage ?? "Invalid value"
    }

    const [firstFieldError] = Object.values(fieldErrors)
    const message = response.status === 422 && firstFieldError ? firstFieldError : (payload.message ?? fallback)

    return { message, fieldErrors, isAbort: false }
  } catch {
    return { message: `${fallback} (HTTP ${response.status})`, fieldErrors: {}, isAbort: false }
  }
}

const listFieldErrors = (fieldErrors: Record<string, string>, limit = 8): string[] =>
  Object.entries(fieldErrors)
    .slice(0, limit)
    .map(([field, message]) => `${field}: ${message}`)

export type { ApiErrorDetails }
export { isAbortError, listFieldErrors, readApiError }
