import type { TranslationQaCountsData, TranslationQaFindingData } from "../../types/generated"
import type { QaSeverity } from "./logic/qa"

interface TranslationKey {
  id: string
  key: string
  default_translation: string | null
  languages_count: number
  languages: string[]
  has_context: boolean
  context: string | null
  created_at: string
  qa: TranslationQaCountsData[]
}

interface Project {
  id: string
  name: string
  slug: string
  default_language: string | null
  target_languages: string[]
}

interface PaginationMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
}

interface TranslationsFilters {
  missing_only: boolean
  qa: QaSeverity | null
  search: string | null
  sort: "key_asc" | "key_desc"
}

interface TranslationLanguage {
  language_code: string
  language_name: string
  value: string
  latest_version: number
  latest_created_at: string | null
  latest_is_ai_translation: boolean
  updated_at: string | null
  value_history: TranslationValueHistory[]
  qa_findings: TranslationQaFindingData[]
}

interface TranslationValueHistory {
  version: number
  created_at: string | null
  value: string
  is_ai_translation: boolean
}

interface TranslationKeyDetail {
  id: string
  key: string
  languages_count: number
  languages: string[]
  has_context: boolean
  context: string | null
  created_at: string | null
  translations: TranslationLanguage[]
}

interface TranslationKeyDetailResponse {
  data: TranslationKeyDetail
}

type TranslateKeysMode = "missing_only" | "overwrite_ai"

interface TranslateKeysResult {
  queued_translations: number
  queued_keys: number
  languages: string[]
  skipped_already_in_progress: number
  skipped_existing: number
  skipped_missing_source: number
}

interface TranslationsState {
  requestId: number
  keys: TranslationKey[]
  project: Project | null
  meta: PaginationMeta | null
  filters: TranslationsFilters
  qa: TranslationQaCountsData | null
  aiPausedReason: string | null
  isLoading: boolean
  error: string | null
}

export type {
  PaginationMeta,
  Project,
  TranslateKeysMode,
  TranslateKeysResult,
  TranslationKey,
  TranslationsFilters,
  TranslationsState,
  TranslationLanguage,
  TranslationValueHistory,
  TranslationKeyDetail,
  TranslationKeyDetailResponse,
}
