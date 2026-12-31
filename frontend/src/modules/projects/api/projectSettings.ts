import api from "../../../api"
import type { GithubConnectionTestResponseData } from "../../../types/generated"
import type {
  AutomaticPrCreationMode,
  ProjectOutputTransformerTemplates,
  ProjectSettings,
  ProjectSettingsMode,
} from "../types"

interface ProjectReference {
  id: string
  name: string
  slug: string
}

interface ProjectSettingsShowResponse {
  data: {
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
    github_access_token_preview: string
    github_webhook_secret_preview: string
    cli_translations_dir: string
    cli_parser_file: string
    cli_extensions: string
    pr_output_transformer: string
  }
  project: ProjectReference
  output_transformer_templates: ProjectOutputTransformerTemplates
}

interface ProjectSettingsUpdateResponse {
  data: {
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
    github_access_token_preview: string
    github_webhook_secret_preview: string
    cli_translations_dir: string
    cli_parser_file: string
    cli_extensions: string
    pr_output_transformer: string
  }
  project: ProjectReference
  output_transformer_templates: ProjectOutputTransformerTemplates
  message: string
}

const fetchProjectSettings = async (teamSlug: string, projectSlug: string): Promise<ProjectSettingsShowResponse> =>
  api.get(`api/teams/${teamSlug}/projects/${projectSlug}/settings`).json<ProjectSettingsShowResponse>()

const updateProjectSettings = async (
  teamSlug: string,
  projectSlug: string,
  settings: ProjectSettings,
): Promise<ProjectSettingsUpdateResponse> =>
  api
    .put(`api/teams/${teamSlug}/projects/${projectSlug}/settings`, {
      json: {
        default_language: settings.default_language,
        translated_languages: settings.translated_languages,
        target_language_rules: settings.target_language_rules,
        translation_rules: settings.translation_rules,
        translation_context: settings.translation_context,
        mode: settings.mode,
        cdn_output_format: settings.cdn_output_format,
        cdn_output_transformer: settings.cdn_output_transformer,
        github_repository: settings.github_repository,
        github_base_branch: settings.github_base_branch,
        automatic_pr_creation: settings.automatic_pr_creation,
        github_access_token: settings.github_access_token,
        github_webhook_secret: settings.github_webhook_secret,
        cli_translations_dir: settings.cli_translations_dir,
        cli_parser_file: settings.cli_parser_file,
        cli_extensions: settings.cli_extensions,
        pr_output_transformer: settings.pr_output_transformer,
      },
    })
    .json<ProjectSettingsUpdateResponse>()

interface TestProjectGithubConnectionPayload {
  github_repository?: string
  github_base_branch?: string
  github_access_token?: string
}

const deleteProjectGithubAccessToken = async (
  teamSlug: string,
  projectSlug: string,
): Promise<ProjectSettingsUpdateResponse> =>
  api
    .delete(`api/teams/${teamSlug}/projects/${projectSlug}/settings/github-access-token`)
    .json<ProjectSettingsUpdateResponse>()

const testProjectGithubConnection = async (
  teamSlug: string,
  projectSlug: string,
  payload: TestProjectGithubConnectionPayload,
): Promise<GithubConnectionTestResponseData> =>
  api
    .post(`api/teams/${teamSlug}/projects/${projectSlug}/settings/github-connection-test`, {
      json: payload,
    })
    .json<GithubConnectionTestResponseData>()

export type {
  ProjectReference,
  ProjectSettingsShowResponse,
  ProjectSettingsUpdateResponse,
  TestProjectGithubConnectionPayload,
}
export { deleteProjectGithubAccessToken, fetchProjectSettings, testProjectGithubConnection, updateProjectSettings }
