import { PROJECT_SETTINGS_MODES } from "../../constants.ts"
import type { ProjectSettings } from "../../types"

type SettingsErrors = Partial<Record<keyof ProjectSettings, string>>

interface SettingsValidationContext {
  githubAccessTokenPreview?: string
  githubWebhookSecretPreview?: string
}

const sections = [
  {
    id: "languages",
    label: "Languages",
    icon: "pi-language",
    fields: [
      "default_language",
      "translated_languages",
    ],
  },
  {
    id: "prompt",
    label: "Translation Rules",
    icon: "pi-sliders-h",
    fields: [
      "translation_rules",
      "translation_context",
      "target_language_rules",
    ],
  },
  {
    id: "cdn",
    label: "Delivery & Output",
    icon: "pi-cloud",
    fields: [
      "mode",
      "cdn_output_format",
      "cdn_output_transformer",
      "github_repository",
      "github_base_branch",
      "automatic_pr_creation",
      "github_access_token",
      "github_webhook_secret",
      "cli_translations_dir",
      "cli_parser_file",
      "cli_extensions",
      "pr_output_transformer",
    ],
  },
] as const

type SettingsSection = (typeof sections)[number]["id"]

const copySettings = (data: ProjectSettings): ProjectSettings => ({
  ...data,
  translated_languages: [
    ...data.translated_languages,
  ],
  target_language_rules: Object.fromEntries(
    data.translated_languages.map((language) => [
      language,
      data.target_language_rules[language] ?? "",
    ]),
  ),
})

const changedFields = (draft: ProjectSettings, saved: ProjectSettings) =>
  sections.flatMap((section) =>
    section.fields.filter((field) => {
      if (field === "target_language_rules") {
        return draft.translated_languages.some(
          (language) => (draft.target_language_rules[language] ?? "") !== (saved.target_language_rules[language] ?? ""),
        )
      }
      if (field === "translated_languages") {
        return (
          draft.translated_languages.length !== saved.translated_languages.length ||
          draft.translated_languages.some((language, index) => language !== saved.translated_languages[index])
        )
      }
      return draft[field] !== saved[field]
    }),
  )

const validateSettings = (settings: ProjectSettings, context: SettingsValidationContext = {}): SettingsErrors => {
  const errors: SettingsErrors = {}
  const languages = settings.translated_languages
  if (!settings.default_language.trim()) {
    errors.default_language = "Default language is required."
  }
  if (!languages.length) {
    errors.translated_languages = "At least one translated language is required."
  } else if (new Set(languages).size !== languages.length) {
    errors.translated_languages = "Duplicate translated languages are not allowed."
  } else if (languages.includes(settings.default_language)) {
    errors.translated_languages = "Translated languages must not include the default language."
  }
  if (!settings.translation_rules.trim()) {
    errors.translation_rules = "Translation rules are required."
  }
  if (!settings.translation_context.trim()) {
    errors.translation_context = "Translation context is required."
  }
  if (settings.mode === PROJECT_SETTINGS_MODES.Cdn && !settings.cdn_output_format) {
    errors.cdn_output_format = "CDN output format is required."
  }
  if (settings.mode === PROJECT_SETTINGS_MODES.PullRequest) {
    if (!settings.github_repository.trim()) {
      errors.github_repository = "GitHub repository is required."
    } else if (!/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/.test(settings.github_repository.trim())) {
      errors.github_repository = "GitHub repository must use owner/repo format."
    }
    if (!settings.github_base_branch.trim()) {
      errors.github_base_branch = "GitHub base branch is required."
    }
    if (!context.githubAccessTokenPreview?.trim() && !settings.github_access_token.trim()) {
      errors.github_access_token = "GitHub access token is required."
    }
    if (settings.automatic_pr_creation === "merge_main_branch") {
      if (!context.githubWebhookSecretPreview?.trim() && !settings.github_webhook_secret.trim()) {
        errors.github_webhook_secret = "GitHub webhook secret is required."
      }
      if (!settings.cli_translations_dir.trim()) {
        errors.cli_translations_dir = "Translations directory is required."
      }
    }
  }
  return errors
}

const fieldErrors = (errors: Record<string, string[]>): SettingsErrors => {
  const result: SettingsErrors = {}
  for (const section of sections) {
    for (const field of section.fields) {
      const key = Object.keys(errors).find((name) => name === field || name.startsWith(`${field}.`))
      const [message] = key ? (errors[key] ?? []) : []
      if (message) {
        result[field] = message
      }
    }
  }
  return result
}

const firstInvalidSection = (errors: SettingsErrors) =>
  sections.find((section) => section.fields.some((field) => errors[field]))?.id

export type { SettingsErrors, SettingsSection }
export { sections, copySettings, changedFields, validateSettings, fieldErrors, firstInvalidSection }
