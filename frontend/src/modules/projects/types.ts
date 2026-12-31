interface Project {
  id: string
  name: string
  slug: string
  created_at: string
}

type ProjectSettingsMode = 1 | 2
type AutomaticPrCreationMode = "never" | "merge_main_branch"

interface ProjectSettingsModeOption {
  label: string
  value: ProjectSettingsMode
}

interface AutomaticPrCreationOption {
  label: string
  value: AutomaticPrCreationMode
  description: string
}

interface ProjectOutputTransformerTemplates {
  pull_request: string
}

interface ProjectSettings {
  mode: ProjectSettingsMode
  default_language: string
  translated_languages: string[]
  target_language_rules: Record<string, string>
  translation_rules: string
  translation_context: string
  cdn_output_format: "json" | "yaml"
  cdn_output_transformer: string
  github_repository: string
  github_base_branch: string
  automatic_pr_creation: AutomaticPrCreationMode
  github_access_token: string
  github_webhook_secret: string
  cli_translations_dir: string
  cli_parser_file: string
  cli_extensions: string
  pr_output_transformer: string
}

interface ProjectsState {
  teamSlug: string | undefined
  requestId: number
  lastProjectByTeam: Record<string, string>
  projects: Project[]
  currentProjectSlug: string | undefined
  isLoading: boolean
  error: string | undefined
}

export type {
  AutomaticPrCreationMode,
  AutomaticPrCreationOption,
  Project,
  ProjectOutputTransformerTemplates,
  ProjectSettings,
  ProjectSettingsMode,
  ProjectSettingsModeOption,
  ProjectsState,
}
