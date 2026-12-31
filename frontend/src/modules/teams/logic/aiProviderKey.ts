import type { TeamAiProviderKeyData, TeamAiProviderKeySettingsData } from "../../../types/generated"

type FormBlocker = "unavailable" | "not-owner" | "plan-required" | "unencrypted-connection" | "classical-connection"

interface ApiErrorBody {
  message?: string
  errors?: Record<string, string[]>
}

const blockerMessages: Record<FormBlocker, string> = {
  unavailable: "This CurlyDots installation is not set up to store team keys.",
  "not-owner": "Only the team owner can add, replace or remove the key.",
  "plan-required":
    "Your team's plan does not include using your own AI provider key. Switch to the paid plan, or settle a failed payment, to add one.",
  "unencrypted-connection":
    "Your browser's connection to CurlyDots is not encrypted, so a key cannot be sent safely. Open CurlyDots over https.",
  "classical-connection":
    "Your browser's connection to CurlyDots does not use post-quantum key exchange, so a key cannot be sent safely. Update your browser, or try without a VPN or company proxy.",
}

/**
 * Why the form must not be offered, checked before the key is typed and sent.
 */
const formBlocker = (
  settings: Pick<
    TeamAiProviderKeySettingsData,
    | "available"
    | "can_manage"
    | "entitled"
    | "encrypted_connection"
    | "post_quantum_connection"
    | "post_quantum_connection_required"
  >,
): FormBlocker | null => {
  if (!settings.available) {
    return "unavailable"
  }
  if (!settings.can_manage) {
    return "not-owner"
  }
  if (!settings.entitled) {
    return "plan-required"
  }
  if (!settings.encrypted_connection) {
    return "unencrypted-connection"
  }
  if (settings.post_quantum_connection_required && settings.post_quantum_connection !== true) {
    return "classical-connection"
  }
  return null
}

const maskedKey = (hint: string): string => `••••••••${hint}`

/**
 * A rejected key stays rejected whatever the plan says; a working key is only in use
 * while the team's plan includes using its own key.
 */
const keyStatus = (
  key: Pick<TeamAiProviderKeyData, "status">,
  entitled: boolean,
): { label: string; severity: "success" | "warn" | "danger" } => {
  if (key.status !== "active") {
    return {
      label: "Rejected by provider",
      severity: "danger",
    }
  }
  return entitled
    ? {
        label: "Active",
        severity: "success",
      }
    : {
        label: "Not in use",
        severity: "warn",
      }
}

/**
 * Mirrors the server's rule: 20 to 512 printable ASCII characters without spaces.
 */
const keyInputProblem = (value: string): string | null => {
  const key = value.trim()
  if (key === "") {
    return "Paste the API key."
  }
  if (!/^[\u0021-\u007E]+$/u.test(key)) {
    return "The API key must not contain spaces or line breaks."
  }
  if (key.length < 20 || key.length > 512) {
    return "This does not look like a complete API key."
  }
  return null
}

/**
 * The message to show for a failed save. Never includes what was submitted.
 */
const submissionError = (
  status: number | undefined,
  body: ApiErrorBody | undefined,
  fallback = "The key could not be saved. Try again.",
): string => {
  const [fieldError] = Object.values(body?.errors ?? {}).flat()
  if (status === 422 && fieldError) {
    return fieldError
  }
  if (status === 429) {
    return "Too many attempts. Wait a minute, then try again."
  }
  return body?.message ?? fallback
}

type TeamRequestOutcome<Answer> =
  | {
      stale: true
    }
  | {
      stale: false
      value: Answer
    }
  | {
      stale: false
      error: unknown
    }

/**
 * Sends a request for the team the page shows right now and reports whether the page
 * still shows that team when the answer arrives. A stale answer, success or failure,
 * describes another team and must not be shown or applied.
 */
const requestForTeam = async <Answer>(
  displayedTeam: () => string,
  request: (teamSlug: string) => Promise<Answer>,
): Promise<TeamRequestOutcome<Answer>> => {
  const teamSlug = displayedTeam()
  try {
    const value = await request(teamSlug)
    return displayedTeam() === teamSlug
      ? {
          stale: false,
          value,
        }
      : {
          stale: true,
        }
  } catch (error) {
    return displayedTeam() === teamSlug
      ? {
          stale: false,
          error,
        }
      : {
          stale: true,
        }
  }
}

export type { ApiErrorBody, FormBlocker, TeamRequestOutcome }
export { blockerMessages, formBlocker, keyInputProblem, keyStatus, maskedKey, requestForTeam, submissionError }
