import type { TranslateKeysResult } from "../types"

const PAUSED_REASON_MESSAGES: Record<string, string> = {
  insufficient_credit: "AI translation is paused because your team has no AI credit left.",
  payment_failed: "AI translation is paused until your team's failed payment is resolved.",
  spend_paused: "AI translation is currently paused.",
  key_rejected: "AI translation is paused because your team's AI provider key was rejected.",
  plan_required: "AI translation is paused because using your team's own AI key requires the Cloud plan.",
}

const pausedReasonMessage = (reason: string | null): string | null => {
  if (!reason) {
    return null
  }

  return PAUSED_REASON_MESSAGES[reason] ?? "AI translation is currently paused for this team."
}

interface TranslateSubmitState {
  keyCount: number
  targetLanguages: string[]
  allLanguages: boolean
  selectedLanguages: string[]
  aiPausedReason: string | null
}

const resolveTargetLanguages = (
  targetLanguages: string[],
  allLanguages: boolean,
  selectedLanguages: string[],
): string[] | undefined => {
  if (allLanguages) {
    return undefined
  }

  return selectedLanguages.filter((language) => targetLanguages.includes(language))
}

const canSubmitTranslate = ({
  keyCount,
  targetLanguages,
  allLanguages,
  selectedLanguages,
  aiPausedReason,
}: TranslateSubmitState): boolean => {
  if (keyCount <= 0 || targetLanguages.length === 0 || aiPausedReason !== null) {
    return false
  }

  if (allLanguages) {
    return true
  }

  return (resolveTargetLanguages(targetLanguages, false, selectedLanguages)?.length ?? 0) > 0
}

const pluralize = (count: number, singular: string, plural = `${singular}s`): string =>
  `${count} ${count === 1 ? singular : plural}`

const formatTranslateSummary = (result: TranslateKeysResult): string => {
  const notes: string[] = []
  if (result.skipped_already_in_progress > 0) {
    notes.push(`${result.skipped_already_in_progress} already in progress`)
  }
  if (result.skipped_existing > 0) {
    notes.push(`${result.skipped_existing} skipped`)
  }
  if (result.skipped_missing_source > 0) {
    notes.push(`${pluralize(result.skipped_missing_source, "key")} missing source text`)
  }

  const suffix = notes.length > 0 ? ` (${notes.join(", ")})` : ""

  if (result.queued_translations === 0) {
    return `No translations queued${suffix}.`
  }

  return `Queued ${pluralize(result.queued_translations, "translation")} across ${pluralize(result.queued_keys, "key")}${suffix}.`
}

const isInteractiveRowClickTarget = (target: EventTarget | null): boolean => {
  if (!target || typeof (target as { closest?: unknown }).closest !== "function") {
    return false
  }

  return Boolean(
    (target as HTMLElement).closest(
      ".p-selection-column, .p-checkbox, input, label, button, a",
    ),
  )
}

export {
  canSubmitTranslate,
  formatTranslateSummary,
  isInteractiveRowClickTarget,
  pausedReasonMessage,
  resolveTargetLanguages,
}
