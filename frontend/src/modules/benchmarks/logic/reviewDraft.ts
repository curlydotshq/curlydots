import type { ReviewPayload } from "../api/benchmarks"
import type { BenchmarkResult, Verdict } from "../types"

interface ReviewDraft {
  decision: Verdict | null
  notes: string
  preferenceOnly: boolean
  approveReference: boolean
  referenceText: string
}

const emptyReviewDraft = (result: BenchmarkResult | null): ReviewDraft => ({
  decision: null,
  notes: "",
  preferenceOnly: false,
  approveReference: false,
  referenceText: result?.final_translation ?? "",
})

/**
 * References can only be approved through an explicit "acceptable" human decision.
 */
const canApproveReference = (draft: ReviewDraft, result: BenchmarkResult | null): boolean =>
  draft.decision === "acceptable" && Boolean(result?.case_still_exists)

const canMarkPreferenceOnly = (draft: ReviewDraft): boolean => draft.decision === "acceptable"

const normalizeReviewDraft = (draft: ReviewDraft, result: BenchmarkResult | null): ReviewDraft => ({
  ...draft,
  preferenceOnly: canMarkPreferenceOnly(draft) ? draft.preferenceOnly : false,
  approveReference: canApproveReference(draft, result) ? draft.approveReference : false,
})

const reviewPayload = (draft: ReviewDraft, result: BenchmarkResult | null): ReviewPayload | null => {
  if (!draft.decision) {
    return null
  }

  const normalized = normalizeReviewDraft(draft, result)

  return {
    decision: draft.decision,
    notes: normalized.notes.trim() === "" ? null : normalized.notes.trim(),
    preference_only: normalized.preferenceOnly,
    approve_reference: normalized.approveReference,
    reference_text: normalized.approveReference ? normalized.referenceText.trim() || null : null,
  }
}

export type { ReviewDraft }
export { canApproveReference, canMarkPreferenceOnly, emptyReviewDraft, normalizeReviewDraft, reviewPayload }
