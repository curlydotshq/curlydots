<template>
  <SettingsPage v-model:section="activeSection" title="Project Settings" :sections="rail">
    <template v-if="isLoading || !settings" #state>
      <div v-if="isLoading" class="page-state"><ProgressSpinner /></div>
      <div v-else class="page-state">
        <Message severity="error">{{ errorMessage }}</Message>
        <Button label="Retry" icon="pi pi-refresh" severity="secondary" @click="load" />
      </div>
    </template>

    <div v-if="settings" ref="pane" :inert="isSaving">
      <Message v-if="incompleteIssues.length > 0" severity="warn" class="incomplete-banner">
        <div class="incomplete-banner-content">
          <strong>Project settings are incomplete.</strong>
          <ul>
            <li v-for="issue in incompleteIssues" :key="issue.field">
              <button
                v-if="issue.sectionId !== activeSection"
                type="button"
                class="incomplete-section-link"
                @click="activeSection = issue.sectionId"
              >
                {{ issue.sectionLabel }}:
              </button>
              <span v-else class="incomplete-section-name">{{ issue.sectionLabel }}:</span>
              {{ issue.message }}
            </li>
          </ul>
        </div>
      </Message>

      <ProjectGeneralSection
        v-if="activeSection === 'general'"
        v-model:draft-name="projectNameDraft"
        :project-name="projectName"
        :project-slug="projectSlug"
        :project-id="projectId"
        :can-manage="canManageProject"
        :saving="isRenamingProject"
        :disable-rename="isSaving"
        :error="renameErrorMessage"
        :name-error="renameNameError"
        :success="renameSuccessMessage"
        @rename="renameCurrentProject"
        @draft-change="clearRenameFeedback"
      />

      <ProjectDangerZoneSection
        v-else-if="activeSection === 'danger'"
        :project-name="projectName"
        :can-manage="canManageProject"
        :deleting="isDeletingProject"
        @request-delete="openDeleteProjectDialog"
      />

      <ProjectSettingsForm
        v-else
        v-model="settings"
        :active-section="activeSection"
        :errors="errors"
        form-mode="update"
        :team-slug="teamSlug"
        :project-slug="projectSlug"
        :github-access-token-preview="githubAccessTokenPreview"
        :github-webhook-secret-preview="githubWebhookSecretPreview"
        :secret-editing-reset-version="secretEditingResetVersion"
        :output-transformer-templates="outputTransformerTemplates"
        :is-testing-github-connection="isTestingGithubConnection"
        :is-github-connection-test-stale="isGithubConnectionTestStale"
        :github-connection-test-error="githubConnectionTestError"
        :github-connection-test-result="githubConnectionTestResult"
        @delete-github-access-token="openDeleteGithubAccessTokenDialog"
        @test-github-connection="testGithubConnection"
      />
    </div>

    <template #footer>
      <ProjectDeleteGithubAccessTokenDialog
        :visible="isDeleteGithubAccessTokenDialogVisible"
        :loading="isDeletingGithubAccessToken"
        @update:visible="isDeleteGithubAccessTokenDialogVisible = $event"
        @confirm="deleteGithubAccessToken"
      />

      <ProjectDeleteDialog
        :visible="isDeleteProjectDialogVisible"
        :project-name="projectName"
        :loading="isDeletingProject"
        :error="deleteProjectError"
        @update:visible="handleDeleteProjectDialogVisible"
        @confirm="deleteCurrentProject"
      />

      <div v-if="isDirty || isSaving || success || errorMessage" class="feedback">
        <Message v-if="errorMessage" severity="error">{{ errorMessage }}</Message>
        <Message v-if="success" severity="success">{{ success }}</Message>
        <div v-if="isDirty || isSaving" class="save-bar">
          <span role="status">{{ isSaving ? "Saving…" : "Unsaved changes" }}</span>
          <Button label="Discard" text severity="secondary" :disabled="isSaving" @click="discard" />
          <Button label="Save changes" :loading="isSaving" :disabled="!isDirty || isSaving" @click="save" />
        </div>
      </div>
    </template>
  </SettingsPage>
</template>

<script setup lang="ts">
import { useQueryClient } from "@tanstack/vue-query"
import Button from "primevue/button"
import Message from "primevue/message"
import ProgressSpinner from "primevue/progressspinner"
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue"
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from "vue-router"

import { isApiError } from "../../../api"
import SettingsPage from "../../../components/SettingsPage.vue"
import type { GithubConnectionTestResponseData } from "../../../types/generated"
import useTeamsStore from "../../teams/stores/teams"
import { glossaryKey } from "../../translations/api/glossary"
import { questionsKey } from "../../translations/api/questions"
import {
  deleteProjectGithubAccessToken,
  fetchProjectSettings,
  testProjectGithubConnection,
  updateProjectSettings,
} from "../api/projectSettings"
import type { ProjectSettingsShowResponse } from "../api/projectSettings"
import ProjectDangerZoneSection from "../components/project-settings/ProjectDangerZoneSection.vue"
import ProjectDeleteDialog from "../components/project-settings/ProjectDeleteDialog.vue"
import ProjectDeleteGithubAccessTokenDialog from "../components/project-settings/ProjectDeleteGithubAccessTokenDialog.vue"
import ProjectGeneralSection from "../components/project-settings/ProjectGeneralSection.vue"
import ProjectSettingsForm from "../components/ProjectSettingsForm.vue"
import { buildLanguageToken, parseLanguageToken } from "../languageTokens"
import { canManageProjectLifecycle, normalizeProjectName } from "../logic/lifecycle"
import {
  changedFields,
  copySettings,
  fieldErrors,
  firstInvalidSection,
  sections,
  validateSettings,
} from "../logic/settings/sections"
import type { SettingsErrors, SettingsSection } from "../logic/settings/sections"
import useProjectsStore from "../stores/projects"
import type { ProjectOutputTransformerTemplates, ProjectSettings } from "../types"

type SettingsPageSection = "general" | SettingsSection | "danger"

const route = useRoute()
const router = useRouter()
const queryClient = useQueryClient()
const projectsStore = useProjectsStore()
const teamsStore = useTeamsStore()
const teamSlug = computed(() => route.params.teamSlug as string)
const projectSlug = computed(() => route.params.projectSlug as string)
const canManageProject = computed(() => canManageProjectLifecycle(teamsStore.currentTeam?.role))
const projectName = ref("")
const projectNameDraft = ref("")
const projectId = ref("")
const activeSection = ref<SettingsPageSection>("general")
const pane = ref<HTMLElement>()
const settings = ref<ProjectSettings>()
const saved = ref<ProjectSettings>()
const isLoading = ref(false)
const isSaving = ref(false)
const isRenamingProject = ref(false)
const renameNameError = ref("")
const renameErrorMessage = ref("")
const renameSuccessMessage = ref("")
const isDeleteProjectDialogVisible = ref(false)
const isDeletingProject = ref(false)
const deleteProjectError = ref("")
const bypassLeaveGuard = ref(false)
const errorMessage = ref("")
const success = ref("")
const attempted = ref(false)
const serverErrors = ref<SettingsErrors>({})
let requestId = 0

const isDirty = computed(
  () =>
    settings.value !== undefined && saved.value !== undefined && changedFields(settings.value, saved.value).length > 0,
)
const isNameDirty = computed(
  () =>
    canManageProject.value &&
    projectName.value !== "" &&
    normalizeProjectName(projectNameDraft.value) !== normalizeProjectName(projectName.value),
)
const hasUnsavedChanges = computed(() => isDirty.value || isNameDirty.value)
const isDeletingGithubAccessToken = ref(false)
const isDeleteGithubAccessTokenDialogVisible = ref(false)
const isTestingGithubConnection = ref(false)
const isGithubConnectionTestStale = ref(false)
const githubConnectionTestError = ref("")
const githubConnectionTestResult = ref<GithubConnectionTestResponseData | null>(null)
const githubAccessTokenPreview = ref("")
const githubWebhookSecretPreview = ref("")
const secretEditingResetVersion = ref(0)
const outputTransformerTemplates = ref<ProjectOutputTransformerTemplates>({ pull_request: "" })

const validation = computed(() =>
  settings.value
    ? validateSettings(settings.value, {
        githubAccessTokenPreview: githubAccessTokenPreview.value,
        githubWebhookSecretPreview: githubWebhookSecretPreview.value,
      })
    : {},
)
const errors = computed<SettingsErrors>(() => (attempted.value ? { ...validation.value, ...serverErrors.value } : {}))
const rail = computed(() => [
  { id: "general" as const, icon: "pi-cog", label: "General", status: "Complete", isDanger: false },
  ...sections.map(({ id, icon, label, fields }) => {
    let status = "Complete"
    if (fields.some((field) => errors.value[field])) {
      status = "Error"
    } else if (fields.some((field) => validation.value[field])) {
      status = "Incomplete"
    }
    return { id, icon, label, status, isDanger: false }
  }),
  { id: "danger" as const, icon: "pi-exclamation-triangle", label: "Danger Zone", status: "Complete", isDanger: true },
])

const incompleteIssues = computed(() =>
  sections.flatMap((section) =>
    section.fields.flatMap((field) => {
      const message = validation.value[field]
      return message ? [{ field, sectionId: section.id, sectionLabel: section.label, message }] : []
    }),
  ),
)

const clearGithubConnectionTest = () => {
  githubConnectionTestError.value = ""
  githubConnectionTestResult.value = null
  isGithubConnectionTestStale.value = false
}

const clearFeedback = () => {
  errorMessage.value = ""
  success.value = ""
  attempted.value = false
  serverErrors.value = {}
}

const discard = () => {
  if (saved.value) {
    settings.value = copySettings(saved.value)
  }
  secretEditingResetVersion.value += 1
  clearGithubConnectionTest()
  clearFeedback()
}

const clearRenameFeedback = () => {
  renameNameError.value = ""
  renameErrorMessage.value = ""
  renameSuccessMessage.value = ""
}

const applyResponse = (response: ProjectSettingsShowResponse, syncNameDraft = false) => {
  projectName.value = response.project.name
  if (syncNameDraft) {
    projectNameDraft.value = response.project.name
  }
  projectId.value = response.project.id
  outputTransformerTemplates.value = response.output_transformer_templates
  githubAccessTokenPreview.value = response.data.github_access_token_preview
  githubWebhookSecretPreview.value = response.data.github_webhook_secret_preview
  const snapshot = copySettings({
    mode: response.data.mode,
    default_language: response.data.default_language,
    translated_languages: response.data.translated_languages,
    target_language_rules: response.data.target_language_rules,
    translation_rules: response.data.translation_rules,
    translation_context: response.data.translation_context,
    cdn_output_format: response.data.cdn_output_format,
    cdn_output_transformer: response.data.cdn_output_transformer,
    github_repository: response.data.github_repository,
    github_base_branch: response.data.github_base_branch,
    automatic_pr_creation: response.data.automatic_pr_creation,
    github_access_token: "",
    github_webhook_secret: "",
    cli_translations_dir: response.data.cli_translations_dir,
    cli_parser_file: response.data.cli_parser_file,
    cli_extensions: response.data.cli_extensions,
    pr_output_transformer: response.data.pr_output_transformer,
  })
  const source = parseLanguageToken(snapshot.default_language)
  if (source) {
    snapshot.default_language = buildLanguageToken(source.languageTag, "neutral")
  }
  saved.value = snapshot
  discard()
}

watch(success, (message, _previous, onCleanup) => {
  if (!message) {
    return
  }
  const timer = setTimeout(() => {
    success.value = ""
  }, 3500)
  onCleanup(() => clearTimeout(timer))
})

watch(renameSuccessMessage, (message, _previous, onCleanup) => {
  if (!message) {
    return
  }
  const timer = setTimeout(() => {
    renameSuccessMessage.value = ""
  }, 3500)
  onCleanup(() => clearTimeout(timer))
})

watch(
  settings,
  (draft, previous) => {
    if (!draft || !previous) {
      return
    }
    const changes = changedFields(draft, previous)
    if (!changes.length) {
      return
    }
    success.value = ""
    errorMessage.value = ""
    for (const field of changes) {
      delete serverErrors.value[field]
      if (
        githubConnectionTestResult.value !== null &&
        (field === "github_repository" || field === "github_base_branch" || field === "github_access_token")
      ) {
        isGithubConnectionTestStale.value = true
      }
    }
    if (!isDirty.value) {
      clearFeedback()
    }
  },
  { flush: "sync" },
)

const load = async () => {
  const id = ++requestId
  isLoading.value = true
  isTestingGithubConnection.value = false
  isSaving.value = false
  settings.value = undefined
  saved.value = undefined
  projectName.value = ""
  projectNameDraft.value = ""
  projectId.value = ""
  activeSection.value = "general"
  isRenamingProject.value = false
  isDeleteProjectDialogVisible.value = false
  isDeletingProject.value = false
  deleteProjectError.value = ""
  bypassLeaveGuard.value = false
  clearRenameFeedback()
  clearGithubConnectionTest()
  clearFeedback()
  try {
    const response = await fetchProjectSettings(teamSlug.value, projectSlug.value)
    if (id === requestId) {
      applyResponse(response, true)
    }
  } catch (error) {
    const body = isApiError(error) ? (error.data ?? {}) : {}
    if (id === requestId) {
      errorMessage.value = body.message || "Failed to load project settings."
    }
  } finally {
    if (id === requestId) {
      isLoading.value = false
    }
  }
}

const onBeforeUnload = (event: BeforeUnloadEvent) => {
  if (bypassLeaveGuard.value || !hasUnsavedChanges.value) {
    return
  }
  event.preventDefault()
}

watch([teamSlug, projectSlug], load, { immediate: true })
onMounted(() => globalThis.addEventListener("beforeunload", onBeforeUnload))
onBeforeUnmount(() => {
  requestId++
  globalThis.removeEventListener("beforeunload", onBeforeUnload)
})

const confirmLeave = () =>
  bypassLeaveGuard.value || !hasUnsavedChanges.value || globalThis.confirm("Discard unsaved project settings?")
onBeforeRouteLeave(confirmLeave)
onBeforeRouteUpdate((to, from) => {
  if (to.params.teamSlug !== from.params.teamSlug || to.params.projectSlug !== from.params.projectSlug) {
    return confirmLeave()
  }
  return true
})

const renameCurrentProject = async (nextName: string): Promise<void> => {
  if (isRenamingProject.value || isSaving.value) {
    return
  }
  const id = requestId
  isRenamingProject.value = true
  clearRenameFeedback()
  try {
    const updated = await projectsStore.renameProject(teamSlug.value, projectSlug.value, {
      name: nextName,
      expectedProjectId: projectId.value || undefined,
    })
    if (id !== requestId) {
      return
    }
    projectName.value = updated.name
    projectNameDraft.value = updated.name
    renameSuccessMessage.value = "Project renamed successfully."
  } catch (error) {
    const body = isApiError(error) ? (error.data ?? {}) : {}
    if (id !== requestId) {
      return
    }
    const nameError = body.errors?.name?.[0]
    if (nameError) {
      renameNameError.value = nameError
    } else {
      renameErrorMessage.value = body.message || "Failed to rename project."
    }
  } finally {
    if (id === requestId) {
      isRenamingProject.value = false
    }
  }
}

const openDeleteProjectDialog = (): void => {
  deleteProjectError.value = ""
  isDeleteProjectDialogVisible.value = true
}

const handleDeleteProjectDialogVisible = (visible: boolean): void => {
  if (!visible && isDeletingProject.value) {
    return
  }
  isDeleteProjectDialogVisible.value = visible
  if (!visible) {
    deleteProjectError.value = ""
  }
}

const deleteCurrentProject = async (): Promise<void> => {
  if (isDeletingProject.value) {
    return
  }
  const deletingTeamSlug = teamSlug.value
  const deletingProjectSlug = projectSlug.value
  const deletingProjectId = projectId.value
  const deletingProjectName = projectName.value

  isDeletingProject.value = true
  deleteProjectError.value = ""
  let deleted = false
  try {
    await projectsStore.deleteProject(deletingTeamSlug, deletingProjectSlug, {
      expectedProjectId: deletingProjectId,
      confirmName: deletingProjectName,
    })
    deleted = true
  } catch (error) {
    const body = isApiError(error) ? (error.data ?? {}) : {}
    deleteProjectError.value = body.message || "Failed to delete project."
  } finally {
    isDeletingProject.value = false
  }

  if (!deleted) {
    return
  }

  queryClient.removeQueries({ queryKey: questionsKey(deletingTeamSlug, deletingProjectSlug) })
  queryClient.removeQueries({ queryKey: glossaryKey(deletingTeamSlug, deletingProjectSlug) })
  queryClient.removeQueries({ queryKey: ["projectSettings", deletingTeamSlug, deletingProjectSlug] })
  void queryClient.invalidateQueries({ queryKey: ["dashboard"] })
  void queryClient.invalidateQueries({ queryKey: ["usage", deletingTeamSlug] })
  void queryClient.invalidateQueries({ queryKey: ["billing", deletingTeamSlug] })

  bypassLeaveGuard.value = true
  isDeleteProjectDialogVisible.value = false

  const currentParams = router.currentRoute.value.params
  if (currentParams.teamSlug === deletingTeamSlug && currentParams.projectSlug === deletingProjectSlug) {
    await router.replace({
      name: "team-projects",
      params: {
        teamSlug: deletingTeamSlug,
      },
    })
  }
}

const openDeleteGithubAccessTokenDialog = (): void => {
  errorMessage.value = ""
  success.value = ""
  isDeleteGithubAccessTokenDialogVisible.value = true
}

const deleteGithubAccessToken = async (): Promise<void> => {
  isDeletingGithubAccessToken.value = true
  errorMessage.value = ""
  success.value = ""
  try {
    const response = await deleteProjectGithubAccessToken(teamSlug.value, projectSlug.value)
    githubAccessTokenPreview.value = response.data.github_access_token_preview
    if (settings.value) {
      settings.value = { ...settings.value, github_access_token: "" }
    }
    delete serverErrors.value.github_access_token
    clearGithubConnectionTest()
    success.value = response.message || "GitHub access token deleted."
    isDeleteGithubAccessTokenDialogVisible.value = false
  } catch (error) {
    const body = isApiError(error) ? (error.data ?? {}) : {}
    errorMessage.value = body.message || "Failed to delete the GitHub access token."
  } finally {
    isDeletingGithubAccessToken.value = false
  }
}

const testGithubConnection = async (): Promise<void> => {
  if (!settings.value || isTestingGithubConnection.value) {
    return
  }

  const id = requestId
  isTestingGithubConnection.value = true
  githubConnectionTestError.value = ""
  isGithubConnectionTestStale.value = false

  try {
    const response = await testProjectGithubConnection(teamSlug.value, projectSlug.value, {
      github_repository: settings.value.github_repository,
      github_base_branch: settings.value.github_base_branch,
      github_access_token: settings.value.github_access_token,
    })
    if (id !== requestId) {
      return
    }
    githubConnectionTestResult.value = response
  } catch (error) {
    if (id !== requestId) {
      return
    }
    const body = isApiError(error) ? (error.data ?? {}) : {}
    if (body.errors) {
      attempted.value = true
      serverErrors.value = { ...serverErrors.value, ...fieldErrors(body.errors) }
      githubConnectionTestError.value = ""
    } else {
      githubConnectionTestError.value = body.message || "Failed to test GitHub connection."
    }
    githubConnectionTestResult.value = null
  } finally {
    if (id === requestId) {
      isTestingGithubConnection.value = false
    }
  }
}

const showErrors = () => {
  const section = firstInvalidSection(errors.value)
  if (!section) {
    return false
  }
  activeSection.value = section
  void focusFirstError()
  return true
}

const focusFirstError = async () => {
  await nextTick()
  const errorEl = pane.value?.querySelector<HTMLElement>(".error-text")
  errorEl?.scrollIntoView({ block: "center" })
  const field = errorEl?.closest(".field")
  const control = field?.querySelector<HTMLElement>("textarea, input, button, [tabindex='0']")
  control?.focus()
}

const save = async () => {
  if (!settings.value || !isDirty.value || isSaving.value) {
    return
  }
  clearFeedback()
  attempted.value = true
  if (showErrors()) {
    return
  }

  const id = requestId
  isSaving.value = true
  try {
    const response = await updateProjectSettings(teamSlug.value, projectSlug.value, settings.value)
    if (id !== requestId) {
      return
    }
    applyResponse(response)
    success.value = response.message || "Project settings saved."
  } catch (error) {
    const body = isApiError(error) ? (error.data ?? {}) : {}
    if (id !== requestId) {
      return
    }
    if (body.errors) {
      serverErrors.value = fieldErrors(body.errors)
    }
    if (!showErrors()) {
      errorMessage.value = body.message || "Failed to save project settings."
    }
  } finally {
    if (id === requestId) {
      isSaving.value = false
    }
  }
}
</script>

<style scoped>
.incomplete-banner {
  margin-bottom: 1.5rem;
}
.incomplete-banner-content {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}
.incomplete-banner-content ul {
  margin: 0;
  padding-left: 1.125rem;
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}
.incomplete-section-link {
  border: 0;
  padding: 0;
  margin-right: 0.25rem;
  background: transparent;
  color: inherit;
  font: inherit;
  font-weight: 600;
  text-decoration: underline;
  cursor: pointer;
}
.incomplete-section-name {
  margin-right: 0.25rem;
  font-weight: 600;
}
.feedback {
  position: sticky;
  bottom: 0;
  z-index: 3;
  border-top: 1px solid var(--p-surface-600);
  background: var(--p-surface-900);
}
.feedback > .p-message {
  margin: 0.75rem var(--page-gutter);
}
.save-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 0.75rem;
  min-height: var(--bar-height);
  box-sizing: border-box;
  padding: 0.625rem var(--page-gutter);
}
.save-bar span {
  margin-right: auto;
}
</style>
