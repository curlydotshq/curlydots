import { languageDisplayName } from "../../projects/languageTokens.ts"

interface MonthOption {
  value: string
  label: string
}

/** What every usage summary has, whether it groups by project or by model. */
interface UsageBreakdownRow {
  requests: number
  billed_usd_micros: number
  charged_usd_micros: number | null
  failed_requests?: number
  team_key_requests?: number
}

/**
 * The current month (UTC, as the server counts) and the months before it, newest first.
 */
const recentMonths = (now: Date, count: number): MonthOption[] =>
  Array.from({ length: count }, (_unused, index) => {
    const date = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - index, 1))
    return {
      value: `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, "0")}`,
      label: date.toLocaleDateString("en-US", { month: "long", year: "numeric", timeZone: "UTC" }),
    }
  })

const keyLabel = (credentialSource: string): string => (credentialSource === "team" ? "Your key" : "CurlyDots")

const languageLabel = (language: string): string => {
  try {
    return languageDisplayName(language)
  } catch {
    // Intl rejects malformed tags.
    return language
  }
}

/** What a request without a translation key was for. */
const featureLabels: Record<string, string> = {
  benchmark: "Benchmark",
  glossary: "Terminology",
  translation_repair: "Automatic correction",
  translation_questions: "Combining questions",
  translation_qa: "Quality check",
}

export type { MonthOption, UsageBreakdownRow }
export { featureLabels, recentMonths, keyLabel, languageLabel }
