import type { PaginationMeta, TranslationsFilters } from "../types"

/** An empty list only means an empty project when no filter could have hidden its keys. */
const hasNoKeys = (meta: PaginationMeta | null, filters: TranslationsFilters): boolean =>
  meta?.total === 0 && !filters.search && !filters.missing_only && !filters.qa

export default hasNoKeys
