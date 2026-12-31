import api from "../../../api"

interface LanguageCatalogEntry {
  tag: string
  name: string
  descriptions: string[]
  search_text: string
}

interface LanguageCatalogResponse {
  data: LanguageCatalogEntry[]
}

interface FetchLanguageCatalogOptions {
  search?: string
  limit?: number
}

const clampLimit = (limit: number): number => Math.max(1, Math.min(Math.trunc(limit), 500))

const fetchLanguageCatalog = async (options: FetchLanguageCatalogOptions = {}): Promise<LanguageCatalogResponse> =>
  api
    .get("api/languages", {
      searchParams: {
        ...(options.search && options.search.trim() !== ""
          ? {
              search: options.search.trim(),
            }
          : {}),
        ...(typeof options.limit === "number" && Number.isFinite(options.limit)
          ? {
              limit: String(clampLimit(options.limit)),
            }
          : {}),
      },
    })
    .json<LanguageCatalogResponse>()

export type { LanguageCatalogEntry, LanguageCatalogResponse }
export { fetchLanguageCatalog }
