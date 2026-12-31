<template>
  <div class="settings-form" :class="{ section: activeSection !== 'all' && activeSection !== 'rules-output' }">
    <ProjectDefaultLanguageField
      v-if="showLanguages"
      :options="defaultLanguageOptions"
      :selectedTag="defaultSelectedTag"
      :customLanguageInput="defaultCustomLanguageInput"
      :customLanguageTag="CUSTOM_LANGUAGE_TAG"
      :error="errors?.default_language"
      @update:selectedTag="setDefaultSelectedTag"
      @update:customLanguageInput="setDefaultCustomLanguageInput"
      @filter="handleDefaultFilter"
      @hide="handleDefaultSelectHide"
    />

    <ProjectTranslatedLanguagesSection
      v-if="showLanguages"
      :translatedLanguages="translatedLanguages"
      :languageNames="languageNameByTag"
      :error="errors?.translated_languages"
      :catalogError="languageCatalogError"
      @add-language="openAddLanguageModal"
      @remove-language="requestRemoveTranslatedLanguage"
    />

    <div v-if="showPrompt" class="field">
      <label for="translation-rules">Global Translation Rules</label>
      <small v-if="activeSection === 'prompt'" class="hint-text"
        >Set the tone, terminology and formatting every translation should follow.</small
      >
      <Textarea
        id="translation-rules"
        v-model="translationRules"
        placeholder='Never translate "CurlyDots", but always keep it as is. Keep the tone friendly &amp; modern.'
        :autoResize="activeSection === 'all'"
        :rows="activeSection === 'prompt' ? 7 : 3"
        class="w-full"
        :invalid="!!errors?.translation_rules"
      />
      <small v-if="errors?.translation_rules" class="error-text">
        {{ errors.translation_rules }}
      </small>
    </div>

    <div v-if="showPrompt" class="field">
      <label for="translation-context">Global Translation Context</label>
      <small v-if="activeSection === 'prompt'" class="hint-text"
        >Describe your product, who uses it and where the translated text appears.</small
      >
      <Textarea
        id="translation-context"
        v-model="translationContext"
        placeholder="The translations are for a backend interface to manage translations."
        :autoResize="activeSection === 'all'"
        :rows="activeSection === 'prompt' ? 7 : 3"
        class="w-full"
        :invalid="!!errors?.translation_context"
      />
      <small v-if="errors?.translation_context" class="error-text">
        {{ errors.translation_context }}
      </small>
    </div>

    <ProjectTargetLanguageRulesField
      v-if="showPrompt"
      :translatedLanguages="translatedLanguages"
      :languageNames="languageNameByTag"
      :activeLanguage="activeRuleLanguage"
      :activeRuleValue="activeRuleValue"
      :error="errors?.target_language_rules"
      @set-active-language="setActiveRuleLanguage"
      @update-active-rule="updateActiveRule"
    />

    <div v-if="showCdn && isUpdateForm" class="field">
      <label id="project-mode-label">Mode</label>
      <Select
        aria-labelledby="project-mode-label"
        v-model="mode"
        :options="projectSettingsModeOptions"
        optionLabel="label"
        optionValue="value"
        placeholder="Select mode"
        class="w-full"
        :invalid="!!errors?.mode"
      />
      <small v-if="errors?.mode" class="error-text">
        {{ errors.mode }}
      </small>
    </div>

    <div v-if="showCdn && isCdnMode" class="field">
      <label id="cdn-output-format-label">CDN Output Format</label>
      <Select
        aria-labelledby="cdn-output-format-label"
        v-model="cdnOutputFormat"
        :options="cdnOutputFormatOptions"
        optionLabel="label"
        optionValue="value"
        placeholder="Select format"
        class="w-full"
        :invalid="!!errors?.cdn_output_format"
      />
      <small v-if="errors?.cdn_output_format" class="error-text">
        {{ errors.cdn_output_format }}
      </small>
    </div>

    <ProjectOutputTransformerField
      v-if="props.showCdnOutputTransformer && showCdn && isCdnMode"
      v-model="cdnOutputTransformer"
      :error="errors?.cdn_output_transformer"
    />

    <div v-if="showCdn && isUpdateForm && isPullRequestMode" class="field">
      <label for="github-repository">GitHub Repository</label>
      <InputText
        id="github-repository"
        v-model="githubRepository"
        placeholder="owner/repo"
        class="w-full"
        :invalid="!!errors?.github_repository"
      />
      <small class="hint-text">Use the target repository in owner/repo format.</small>
      <small v-if="errors?.github_repository" class="error-text">
        {{ errors.github_repository }}
      </small>
    </div>

    <div v-if="showCdn && isUpdateForm && isPullRequestMode" class="field">
      <label for="github-base-branch">GitHub Base Branch</label>
      <InputText
        id="github-base-branch"
        v-model="githubBaseBranch"
        placeholder="main"
        class="w-full"
        :invalid="!!errors?.github_base_branch"
      />
      <small v-if="errors?.github_base_branch" class="error-text">
        {{ errors.github_base_branch }}
      </small>
    </div>

    <div v-if="showCdn && isUpdateForm && isPullRequestMode" class="field">
      <label id="automatic-pr-creation-label">PR creation</label>
      <Select
        aria-labelledby="automatic-pr-creation-label"
        v-model="automaticPrCreation"
        :options="automaticPrCreationOptions"
        optionLabel="label"
        optionValue="value"
        class="w-full"
        :invalid="!!errors?.automatic_pr_creation"
      >
        <template #value="{ value }">
          <div v-if="value" class="descriptive-select-value">
            <span>{{ automaticPrCreationOptions.find((option) => option.value === value)?.label ?? value }}</span>
          </div>
          <span v-else class="select-placeholder">Select PR creation</span>
        </template>
        <template #option="{ option }">
          <div class="descriptive-select-option">
            <span>{{ option.label }}</span>
            <small>
              <template v-if="option.value === 'merge_main_branch'">
                After syncing translations via <code>curlydots translations sync</code>, CurlyDots automatically creates
                a PR once translations are ready.
              </template>
              <template v-else>
                You can use <code>curlydots translations sync</code> to trigger PR creation manually.
              </template>
            </small>
          </div>
        </template>
      </Select>
      <small class="hint-text">
        <template v-if="isAutomaticPrCreationEnabled">
          After syncing translations via <code>curlydots translations sync</code>, CurlyDots automatically creates a PR
          once translations are ready.
        </template>
        <template v-else>
          You can use <code>curlydots translations sync</code> to trigger PR creation manually.
        </template>
      </small>
      <small v-if="errors?.automatic_pr_creation" class="error-text">
        {{ errors.automatic_pr_creation }}
      </small>
    </div>

    <div v-if="showCdn && isUpdateForm && isPullRequestMode && isAutomaticPrCreationEnabled" class="field">
      <div class="field-label-row">
        <label for="github-webhook-secret">GitHub Webhook Secret</label>
        <button
          v-tooltip.top="GITHUB_WEBHOOK_SECRET_TOOLTIP"
          type="button"
          class="field-tooltip-button"
          aria-label="About GitHub webhook secret"
        >
          <i class="pi pi-info-circle" aria-hidden="true" />
        </button>
      </div>
      <InputText
        id="github-webhook-secret"
        v-model="githubWebhookSecretFieldValue"
        :type="githubWebhookSecretInputType"
        placeholder="Webhook secret"
        :class="{
          'w-full': true,
          'github-token-preview-input': isShowingGithubWebhookSecretPreviewInField,
        }"
        :invalid="!!errors?.github_webhook_secret"
        @focus="handleGithubWebhookSecretFocus"
        @blur="handleGithubWebhookSecretBlur"
      />
      <small class="hint-text">
        Point your GitHub push webhook to <code>/api/github/webhooks</code> and use the same secret here.
        <a v-if="githubWebhookSettingsUrl" :href="githubWebhookSettingsUrl" target="_blank" rel="noopener noreferrer">
          Open GitHub webhook settings
        </a>
        <a v-else :href="GITHUB_WEBHOOK_DOCS_URL" target="_blank" rel="noopener noreferrer">
          Learn how to configure GitHub webhooks
        </a>
        <template v-if="props.teamSlug && props.projectSlug">
          ·
          <RouterLink
            :to="{
              name: 'team-logs',
              params: { teamSlug: props.teamSlug, section: 'github-webhooks' },
              query: { project: props.projectSlug },
            }"
          >
            View webhook logs
          </RouterLink>
        </template>
      </small>
      <small v-if="errors?.github_webhook_secret" class="error-text">
        {{ errors.github_webhook_secret }}
      </small>
    </div>

    <div v-if="showCdn && isUpdateForm && isPullRequestMode && isAutomaticPrCreationEnabled" class="field-grid">
      <div class="field">
        <label for="cli-translations-dir">CLI Translations Directory</label>
        <InputText
          id="cli-translations-dir"
          v-model="cliTranslationsDir"
          placeholder="translations"
          class="w-full"
          :invalid="!!errors?.cli_translations_dir"
        />
        <small v-if="errors?.cli_translations_dir" class="error-text">
          {{ errors.cli_translations_dir }}
        </small>
      </div>

      <div class="field">
        <label for="cli-parser-file">CLI Parser File</label>
        <InputText
          id="cli-parser-file"
          v-model="cliParserFile"
          placeholder="tools/curlydots-parser.ts"
          class="w-full"
          :invalid="!!errors?.cli_parser_file"
        />
        <small class="hint-text">Optional path inside the repository checkout.</small>
        <small v-if="errors?.cli_parser_file" class="error-text">
          {{ errors.cli_parser_file }}
        </small>
      </div>

      <div class="field">
        <label for="cli-extensions">CLI File Extensions</label>
        <InputText
          id="cli-extensions"
          v-model="cliExtensions"
          placeholder="ts,tsx,vue"
          class="w-full"
          :invalid="!!errors?.cli_extensions"
        />
        <small class="hint-text">Optional comma-separated list.</small>
        <small v-if="errors?.cli_extensions" class="error-text">
          {{ errors.cli_extensions }}
        </small>
      </div>
    </div>

    <div v-if="showCdn && isUpdateForm && isPullRequestMode" class="field">
      <label for="github-access-token">GitHub Access Token</label>
      <InputText
        id="github-access-token"
        v-model="githubAccessTokenFieldValue"
        :type="githubAccessTokenInputType"
        placeholder="github_pat_..."
        :class="{
          'w-full': true,
          'github-token-preview-input': isShowingGithubTokenPreviewInField,
        }"
        :invalid="!!errors?.github_access_token"
        @focus="handleGithubAccessTokenFocus"
        @blur="handleGithubAccessTokenBlur"
      />
      <small class="hint-text">
        <a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener noreferrer"
          >Create a fine-grained token</a
        >
        with repository permissions: Contents (read and write) and Pull requests (read and write).
      </small>
      <div v-if="canDeleteStoredGithubAccessToken" class="github-token-actions">
        <Button
          type="button"
          label="Delete stored token"
          severity="danger"
          text
          @click="emit('deleteGithubAccessToken')"
        />
      </div>
      <GithubConnectionTestPanel
        :loading="props.isTestingGithubConnection"
        :disabled="!canTestGithubConnection"
        :stale="props.isGithubConnectionTestStale"
        :error="props.githubConnectionTestError"
        :result="props.githubConnectionTestResult"
        @test="emit('testGithubConnection')"
      />
      <small v-if="errors?.github_access_token" class="error-text">
        {{ errors.github_access_token }}
      </small>
    </div>

    <ProjectOutputTransformerField
      v-if="showCdn && isUpdateForm && isPullRequestMode"
      v-model="prOutputTransformer"
      :error="errors?.pr_output_transformer"
      label="Pull Request Output Transformer (TypeScript)"
      labelId="pr-output-transformer-label"
      hintLineOne="Define function getPullRequestFiles(translationsByLanguage, metadata) and return { filename, content }[]."
      hintLineTwo="Example: function getPullRequestFiles(translationsByLanguage, metadata) { ... }"
    />

    <ProjectAddLanguageDialog
      v-if="showLanguages"
      :visible="isAddLanguageModalVisible"
      :options="addLanguageOptions"
      :selectedTag="addLanguageSelectedTag"
      :customInput="addLanguageCustomInput"
      :formality="addLanguageFormality"
      :isCustomMode="isAddLanguageCustomMode"
      :canConfirm="canConfirmAddLanguage"
      @update:visible="setAddLanguageModalVisible"
      @update:selectedTag="setAddLanguageSelectedTag"
      @update:customInput="setAddLanguageCustomInput"
      @update:formality="setAddLanguageFormality"
      @filter="handleAddLanguageFilter"
      @hide="handleAddLanguageSelectHide"
      @cancel-custom-mode="cancelAddLanguageCustomMode"
      @confirm="confirmAddLanguage"
    />

    <ProjectRemoveLanguageDialog
      v-if="showLanguages"
      :visible="isRemoveLanguageDialogVisible"
      :language="languagePendingRemoval"
      :languageNames="languageNameByTag"
      @update:visible="setRemoveLanguageDialogVisible"
      @confirm="confirmRemoveTranslatedLanguage"
    />

    <small v-if="showLanguages && isLanguageCatalogLoading" class="hint-text">Loading language catalog...</small>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Select from "primevue/select"
import Textarea from "primevue/textarea"
import vTooltip from "primevue/tooltip"
import { computed, ref, watch } from "vue"

import type { GithubConnectionTestResponseData } from "../../../types/generated"
import { PROJECT_SETTINGS_MODES } from "../constants"
import type { SettingsErrors, SettingsSection } from "../logic/settings/sections"
import useProjectSettingsForm from "../logic/settings/useProjectSettingsForm"
import type { ProjectOutputTransformerTemplates, ProjectSettings } from "../types"
import GithubConnectionTestPanel from "./project-settings/GithubConnectionTestPanel.vue"
import ProjectAddLanguageDialog from "./project-settings/ProjectAddLanguageDialog.vue"
import ProjectDefaultLanguageField from "./project-settings/ProjectDefaultLanguageField.vue"
import ProjectOutputTransformerField from "./project-settings/ProjectOutputTransformerField.vue"
import ProjectRemoveLanguageDialog from "./project-settings/ProjectRemoveLanguageDialog.vue"
import ProjectTargetLanguageRulesField from "./project-settings/ProjectTargetLanguageRulesField.vue"
import ProjectTranslatedLanguagesSection from "./project-settings/ProjectTranslatedLanguagesSection.vue"

const GITHUB_WEBHOOK_DOCS_URL = "https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks"
const GITHUB_WEBHOOK_SECRET_TOOLTIP =
  "Used to verify GitHub push webhooks before running automatic translation sync. Keep it private; if you change it, update the secret in GitHub too."
const GITHUB_REPOSITORY_PATTERN = /^(?<owner>[A-Za-z0-9_.-]+)\/(?<repository>[A-Za-z0-9_.-]+)$/

interface Props {
  activeSection?: SettingsSection | "all" | "rules-output"
  modelValue: ProjectSettings
  errors?: SettingsErrors
  formMode?: "create" | "update"
  showCdnOutputTransformer?: boolean
  githubAccessTokenPreview?: string
  githubWebhookSecretPreview?: string
  secretEditingResetVersion?: number
  outputTransformerTemplates?: ProjectOutputTransformerTemplates
  teamSlug?: string
  projectSlug?: string
  isTestingGithubConnection?: boolean
  isGithubConnectionTestStale?: boolean
  githubConnectionTestError?: string
  githubConnectionTestResult?: GithubConnectionTestResponseData | null
}

interface Emits {
  (event: "update:modelValue", value: ProjectSettings): void
  (event: "deleteGithubAccessToken" | "testGithubConnection"): void
}

const props = withDefaults(defineProps<Props>(), {
  activeSection: "all",
  errors: () => ({}),
  formMode: "update",
  showCdnOutputTransformer: true,
  githubAccessTokenPreview: "",
  githubWebhookSecretPreview: "",
  secretEditingResetVersion: 0,
  outputTransformerTemplates: () => ({ pull_request: "" }),
  teamSlug: "",
  projectSlug: "",
  isTestingGithubConnection: false,
  isGithubConnectionTestStale: false,
  githubConnectionTestError: "",
  githubConnectionTestResult: null,
})
const emit = defineEmits<Emits>()

const showLanguages = computed(() => props.activeSection === "all" || props.activeSection === "languages")
const showPrompt = computed(
  () => props.activeSection === "all" || props.activeSection === "prompt" || props.activeSection === "rules-output",
)
const showCdn = computed(
  () => props.activeSection === "all" || props.activeSection === "cdn" || props.activeSection === "rules-output",
)

const settings = computed({
  get: (): ProjectSettings => props.modelValue,
  set: (value: ProjectSettings): void => emit("update:modelValue", value),
})

const githubAccessTokenPreview = computed((): string => props.githubAccessTokenPreview?.trim() ?? "")
const githubWebhookSecretPreview = computed((): string => props.githubWebhookSecretPreview?.trim() ?? "")
const outputTransformerTemplates = computed(
  (): ProjectOutputTransformerTemplates =>
    props.outputTransformerTemplates ?? {
      pull_request: "",
    },
)
const isUpdateForm = computed((): boolean => props.formMode === "update")
const isEditingGithubAccessToken = ref(false)
const isEditingGithubWebhookSecret = ref(false)

watch(
  () => props.secretEditingResetVersion,
  () => {
    isEditingGithubAccessToken.value = false
    isEditingGithubWebhookSecret.value = false
  },
)

const {
  CUSTOM_LANGUAGE_TAG,
  projectSettingsModeOptions,
  automaticPrCreationOptions,
  defaultSelectedTag,
  defaultCustomLanguageInput,
  defaultLanguageOptions,
  translatedLanguages,
  translationRules,
  translationContext,
  mode,
  cdnOutputFormat,
  cdnOutputFormatOptions,
  cdnOutputTransformer,
  githubRepository,
  githubBaseBranch,
  automaticPrCreation,
  githubAccessToken,
  githubWebhookSecret,
  cliTranslationsDir,
  cliParserFile,
  cliExtensions,
  prOutputTransformer,
  languageNameByTag,
  activeRuleLanguage,
  activeRuleValue,
  isAddLanguageModalVisible,
  addLanguageOptions,
  addLanguageSelectedTag,
  addLanguageCustomInput,
  addLanguageFormality,
  isAddLanguageCustomMode,
  canConfirmAddLanguage,
  isRemoveLanguageDialogVisible,
  languagePendingRemoval,
  languageCatalogError,
  isLanguageCatalogLoading,
  setDefaultSelectedTag,
  setDefaultCustomLanguageInput,
  setAddLanguageModalVisible,
  setAddLanguageSelectedTag,
  setAddLanguageCustomInput,
  setAddLanguageFormality,
  setRemoveLanguageDialogVisible,
  setActiveRuleLanguage,
  updateActiveRule,
  openAddLanguageModal,
  cancelAddLanguageCustomMode,
  confirmAddLanguage,
  requestRemoveTranslatedLanguage,
  confirmRemoveTranslatedLanguage,
  handleDefaultFilter,
  handleDefaultSelectHide,
  handleAddLanguageFilter,
  handleAddLanguageSelectHide,
} = useProjectSettingsForm(settings, {
  autoLoadOutputTransformers: isUpdateForm,
  outputTransformerTemplates,
})

const isCdnMode = computed((): boolean => mode.value === PROJECT_SETTINGS_MODES.Cdn)
const isPullRequestMode = computed((): boolean => mode.value === PROJECT_SETTINGS_MODES.PullRequest)
const isAutomaticPrCreationEnabled = computed((): boolean => automaticPrCreation.value === "merge_main_branch")
const githubWebhookSettingsUrl = computed((): string | null => {
  const repositoryMatch = GITHUB_REPOSITORY_PATTERN.exec(githubRepository.value.trim())
  if (repositoryMatch === null) {
    return null
  }

  const owner = repositoryMatch.groups?.owner ?? ""
  const repository = repositoryMatch.groups?.repository ?? ""

  return `https://github.com/${encodeURIComponent(owner)}/${encodeURIComponent(repository)}/settings/hooks`
})

const isShowingGithubTokenPreviewInField = computed(
  (): boolean =>
    isPullRequestMode.value &&
    githubAccessTokenPreview.value !== "" &&
    githubAccessToken.value.trim() === "" &&
    !isEditingGithubAccessToken.value,
)

const canDeleteStoredGithubAccessToken = computed(
  (): boolean =>
    isPullRequestMode.value && githubAccessTokenPreview.value !== "" && githubAccessToken.value.trim() === "",
)

const canTestGithubConnection = computed(
  (): boolean =>
    isPullRequestMode.value &&
    githubRepository.value.trim() !== "" &&
    githubBaseBranch.value.trim() !== "" &&
    (githubAccessToken.value.trim() !== "" || githubAccessTokenPreview.value !== ""),
)

const githubAccessTokenFieldValue = computed({
  get: (): string =>
    isShowingGithubTokenPreviewInField.value ? githubAccessTokenPreview.value : githubAccessToken.value,
  set: (value: string): void => {
    isEditingGithubAccessToken.value = true
    githubAccessToken.value = value
  },
})

const githubAccessTokenInputType = computed((): "password" | "text" =>
  isShowingGithubTokenPreviewInField.value ? "text" : "password",
)

const isShowingGithubWebhookSecretPreviewInField = computed(
  (): boolean =>
    isPullRequestMode.value &&
    isAutomaticPrCreationEnabled.value &&
    githubWebhookSecretPreview.value !== "" &&
    githubWebhookSecret.value.trim() === "" &&
    !isEditingGithubWebhookSecret.value,
)

const githubWebhookSecretFieldValue = computed({
  get: (): string =>
    isShowingGithubWebhookSecretPreviewInField.value ? githubWebhookSecretPreview.value : githubWebhookSecret.value,
  set: (value: string): void => {
    isEditingGithubWebhookSecret.value = true
    githubWebhookSecret.value = value
  },
})

const githubWebhookSecretInputType = computed((): "password" | "text" =>
  isShowingGithubWebhookSecretPreviewInField.value ? "text" : "password",
)

const handleGithubAccessTokenFocus = (): void => {
  if (!isShowingGithubTokenPreviewInField.value) {
    return
  }

  isEditingGithubAccessToken.value = true
  githubAccessToken.value = ""
}

const handleGithubAccessTokenBlur = (): void => {
  if (githubAccessToken.value.trim() !== "") {
    return
  }

  isEditingGithubAccessToken.value = false
}

const handleGithubWebhookSecretFocus = (): void => {
  if (!isShowingGithubWebhookSecretPreviewInField.value) {
    return
  }

  isEditingGithubWebhookSecret.value = true
  githubWebhookSecret.value = ""
}

const handleGithubWebhookSecretBlur = (): void => {
  if (githubWebhookSecret.value.trim() !== "") {
    return
  }

  isEditingGithubWebhookSecret.value = false
}
</script>

<style scoped>
.settings-form {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.field-grid {
  display: grid;
  gap: 1rem;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
}

.field label {
  font-size: 0.9375rem;
  font-weight: 500;
}

.field-label-row {
  align-items: center;
  display: flex;
  gap: 0.375rem;
}

.field-tooltip-button {
  align-items: center;
  background: transparent;
  border: 0;
  color: var(--p-text-muted-color, #667085);
  cursor: help;
  display: inline-flex;
  font-size: 0.875rem;
  height: 1rem;
  justify-content: center;
  padding: 0;
  width: 1rem;
}

.field-tooltip-button:focus-visible {
  border-radius: 999px;
  outline: 2px solid var(--p-primary-color);
  outline-offset: 2px;
}

.w-full {
  width: 100%;
}

.hint-text {
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
}

.hint-text code,
.descriptive-select-option code {
  background: var(--p-content-hover-background);
  border-radius: var(--p-content-border-radius);
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  padding: 0.1rem 0.35rem;
}

.descriptive-select-option {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.descriptive-select-option small {
  color: var(--p-text-muted-color, #667085);
  font-size: 0.75rem;
  white-space: normal;
}

.descriptive-select-value,
.select-placeholder {
  display: flex;
  align-items: center;
  min-height: 1.25rem;
}

.select-placeholder {
  color: var(--p-text-muted-color, #667085);
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}
.section {
  gap: 2.5rem;
}
.section > .field + .field {
  border-top: 1px solid var(--p-content-border-color);
  padding-top: 2.5rem;
}
.section :deep(.field label) {
  font-size: 1rem;
  font-weight: 500;
}
.section :deep(.p-select) {
  width: min(100%, 24rem);
}
.section :deep(textarea.p-textarea) {
  line-height: 1.55;
  resize: vertical;
  min-height: 8rem;
}
.section .hint-text {
  font-size: 0.9375rem;
  margin-bottom: 0.25rem;
}

.github-token-preview-input {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.github-token-actions {
  display: flex;
  justify-content: flex-start;
}
</style>
