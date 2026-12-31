import type { ExtraTokenUsage, ResultStatus, RunStatus, Verdict } from "../types"

type TagSeverity = "success" | "info" | "warn" | "danger" | "secondary" | "contrast"

const verdictLabels: Record<Verdict, string> = {
  acceptable: "Acceptable",
  minor: "Minor issues",
  major: "Major error",
  critical: "Critical error",
  needs_context: "Needs context",
}

const verdictSeverities: Record<Verdict, TagSeverity> = {
  acceptable: "success",
  minor: "info",
  major: "warn",
  critical: "danger",
  needs_context: "secondary",
}

const runStatusSeverities: Record<RunStatus, TagSeverity> = {
  pending: "secondary",
  running: "info",
  completed: "success",
  cancelled: "warn",
}

const resultStatusLabels: Record<ResultStatus, string> = {
  pending: "Queued",
  processing: "Running",
  completed: "Judged",
  failed: "Failed",
  cancelled: "Cancelled",
}

const languageNames: Record<string, string> = {
  en: "English",
  de: "German",
}

const verdictLabel = (verdict: Verdict | null): string => (verdict ? verdictLabels[verdict] : "Not judged")

const verdictSeverity = (verdict: Verdict | null): TagSeverity => (verdict ? verdictSeverities[verdict] : "secondary")

const runStatusSeverity = (status: RunStatus): TagSeverity => runStatusSeverities[status]

const resultStatusLabel = (status: ResultStatus): string => resultStatusLabels[status]

const directionLabel = (direction: string): string => {
  if (direction === "all") {
    return "All directions"
  }

  const [source, target] = direction.split("-")
  return `${(source ?? "").toUpperCase()} → ${(target ?? "").toUpperCase()}`
}

const languageName = (code: string): string => languageNames[code] ?? code

/**
 * Formats a share of all cases in a run (denominator includes failed and unjudged cases).
 */
const formatShare = (rate: number | null): string => (rate === null ? "—" : `${(rate * 100).toFixed(1)}%`)

const formatCost = (cost: number | null | undefined): string => {
  if (cost === null || cost === undefined) {
    return "Unknown"
  }

  if (cost === 0) {
    return "$0.00"
  }

  return cost < 0.01 ? `$${cost.toFixed(5)}` : `$${cost.toFixed(2)}`
}

const formatTokens = (tokens: number | null | undefined): string =>
  tokens === null || tokens === undefined ? "—" : new Intl.NumberFormat("en-US").format(tokens)

const formatLatency = (milliseconds: number | null | undefined): string => {
  if (milliseconds === null || milliseconds === undefined) {
    return "—"
  }

  return milliseconds >= 1000 ? `${(milliseconds / 1000).toFixed(1)} s` : `${milliseconds} ms`
}

const formatDateTime = (value: string | null): string => {
  if (!value) {
    return "—"
  }

  return new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeStyle: "short" }).format(new Date(value))
}

/**
 * Describes reported cached-input and reasoning tokens. These categories have no
 * configurable rate, so any non-zero amount keeps the call's cost unknown.
 */
const extraUsageLabel = (usage: ExtraTokenUsage | null | undefined): string => {
  if (!usage) {
    return ""
  }

  const parts: string[] = []
  const categories: [number | null | undefined, string][] = [
    [usage.cache_read_input_tokens, "cached input read"],
    [usage.cache_write_input_tokens, "cached input write"],
    [usage.thought_tokens, "reasoning"],
  ]

  for (const [tokens, label] of categories) {
    if (tokens !== null && tokens !== undefined && tokens > 0) {
      parts.push(`${formatTokens(tokens)} ${label}`)
    }
  }

  return parts.join(" · ")
}

/**
 * Compact label for a source link; the full URL stays available as href and title.
 */
const sourceUrlLabel = (url: string): string => {
  try {
    const { hostname } = new URL(url)
    return hostname === "" ? url : hostname.replace(/^www\./, "")
  } catch {
    return url.length > 40 ? `${url.slice(0, 37)}…` : url
  }
}

const errorCategoryLabel = (category: string): string => {
  const words = category.split("_").join(" ")

  return `${words.charAt(0).toUpperCase()}${words.slice(1)}`
}

export type { TagSeverity }
export {
  directionLabel,
  errorCategoryLabel,
  extraUsageLabel,
  formatCost,
  formatDateTime,
  formatLatency,
  formatShare,
  formatTokens,
  languageName,
  resultStatusLabel,
  runStatusSeverity,
  sourceUrlLabel,
  verdictLabel,
  verdictSeverity,
}
