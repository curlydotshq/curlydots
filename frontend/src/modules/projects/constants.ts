import type { ProjectSettingsMode, ProjectSettingsModeOption } from "./types"

const PROJECT_SETTINGS_MODES = {
  Cdn: 1 as ProjectSettingsMode,
  PullRequest: 2 as ProjectSettingsMode,
} as const

const PROJECT_SETTINGS_MODE_OPTIONS: ProjectSettingsModeOption[] = [
  {
    label: "CDN Export",
    value: PROJECT_SETTINGS_MODES.Cdn,
  },
  {
    label: "GitHub Pull Request",
    value: PROJECT_SETTINGS_MODES.PullRequest,
  },
]

export {
  PROJECT_SETTINGS_MODES,
  PROJECT_SETTINGS_MODE_OPTIONS,
}
