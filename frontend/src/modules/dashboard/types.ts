interface DashboardProjectSeries {
  project_id: string
  project_name: string
  project_slug: string
  team_slug: string
  values: number[]
}

interface DashboardChart {
  days: string[]
  series: DashboardProjectSeries[]
}

interface DashboardNeedsSetupCard {
  key: string
  count: number
}

interface DashboardNeedsSetupProject {
  project_id: string
  project_name: string
  project_slug: string
  team_slug: string
  issues: string[]
}

interface DashboardNeedsSetup {
  projects_total: number
  projects_needing_setup: number
  cards: DashboardNeedsSetupCard[]
  projects: DashboardNeedsSetupProject[]
}

interface DashboardLanguageStatus {
  language: string
  translated_keys: number
  total_keys: number
  missing_keys: number
  is_translating: boolean
  qa_errors: number
  qa_warnings: number
}

interface DashboardProjectStatus {
  project_id: string
  project_name: string
  project_slug: string
  team_slug: string
  team_name: string
  default_language: string
  translated_languages: string[]
  total_keys: number
  missing_translations: number
  is_translating: boolean
  qa_errors: number
  qa_warnings: number
  is_starting: boolean
  needs_setup_issues: string[]
  languages: DashboardLanguageStatus[]
  ai_translation_blocked_reason: string | null
}

interface DashboardResponse {
  projects: DashboardProjectStatus[]
  chart: DashboardChart
  needs_setup: DashboardNeedsSetup
}

export {
  type DashboardChart,
  type DashboardLanguageStatus,
  type DashboardProjectStatus,
  type DashboardNeedsSetup,
  type DashboardNeedsSetupCard,
  type DashboardNeedsSetupProject,
  type DashboardProjectSeries,
  type DashboardResponse,
}
