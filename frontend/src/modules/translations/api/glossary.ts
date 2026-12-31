import api from "../../../api"
import type { GlossaryEntryData, GlossarySenseData } from "../../../types/generated"
import type { PaginationMeta } from "../types"

type GlossaryOrigin = "generated" | "user"

interface GlossaryFilter {
  search: string
  target_language: string | null
  origin: GlossaryOrigin | null
  page: number
}

interface GlossaryDraft {
  source_language: string
  target_language: string
  term: string
  senses: GlossarySenseData[]
}

interface GlossaryResponse {
  data: GlossaryEntryData[]
  meta: PaginationMeta
}

const glossaryUrl = (teamSlug: string, projectSlug: string): string =>
  `api/teams/${teamSlug}/projects/${projectSlug}/glossary`

/** Every glossary query of a project starts with this key, so one invalidation refreshes all of them. */
const glossaryKey = (teamSlug: string, projectSlug: string): string[] => ["translationGlossary", teamSlug, projectSlug]

const fetchGlossary = async (teamSlug: string, projectSlug: string, filter: GlossaryFilter): Promise<GlossaryResponse> =>
  api
    .get(glossaryUrl(teamSlug, projectSlug), {
      searchParams: {
        page: filter.page,
        ...(filter.search ? { search: filter.search } : {}),
        ...(filter.target_language ? { target_language: filter.target_language } : {}),
        ...(filter.origin ? { origin: filter.origin } : {}),
      },
    })
    .json<GlossaryResponse>()

const addGlossaryEntry = async (teamSlug: string, projectSlug: string, draft: GlossaryDraft): Promise<void> => {
  await api.post(glossaryUrl(teamSlug, projectSlug), { json: draft })
}

const updateGlossaryEntry = async (
  teamSlug: string,
  projectSlug: string,
  draft: GlossaryDraft & { original_term: string },
): Promise<void> => {
  await api.put(glossaryUrl(teamSlug, projectSlug), { json: draft })
}

const deleteGlossaryEntry = async (
  teamSlug: string,
  projectSlug: string,
  { source_language, target_language, term }: GlossaryEntryData,
): Promise<void> => {
  await api.delete(glossaryUrl(teamSlug, projectSlug), { searchParams: { source_language, target_language, term } })
}

export type { GlossaryDraft, GlossaryOrigin }
export { addGlossaryEntry, deleteGlossaryEntry, fetchGlossary, glossaryKey, updateGlossaryEntry }
