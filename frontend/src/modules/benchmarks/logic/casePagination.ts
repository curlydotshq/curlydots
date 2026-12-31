import type { DatasetDetail } from "../types"

type CasePagination = Pick<DatasetDetail["pagination"], "current_page" | "last_page">

interface CaseTableSource {
  teamSlug: string
  datasetId: string
}

const isSameCaseSource = (current: CaseTableSource, previous: CaseTableSource | undefined): boolean =>
  previous !== undefined && previous.teamSlug === current.teamSlug && previous.datasetId === current.datasetId

/**
 * Page to load after the case table changes: refreshes of the same dataset (edits,
 * removals, verifications, version bumps) keep the current page, clamped to the last
 * page; another team or dataset starts on page 1.
 */
const reloadPage = (current: CaseTableSource, previous: CaseTableSource | undefined, pagination: CasePagination | null): number => {
  if (!isSameCaseSource(current, previous) || pagination === null) {
    return 1
  }

  return Math.min(Math.max(pagination.current_page, 1), Math.max(pagination.last_page, 1))
}

export type { CasePagination, CaseTableSource }
export { isSameCaseSource, reloadPage }
