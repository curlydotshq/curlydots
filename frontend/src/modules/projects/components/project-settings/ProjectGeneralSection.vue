<template>
  <div class="general-section">
    <form class="field" @submit.prevent="submit">
      <label for="project-general-name">Project Name</label>
      <small id="project-general-name-hint" class="hint-text">
        Display name shown across the dashboard, navigation, and CLI. Renaming does not change the project slug or CDN
        URLs.
      </small>
      <div class="name-row">
        <InputText
          id="project-general-name"
          :model-value="draftName"
          class="name-input"
          :maxlength="255"
          :disabled="!canManage || saving || disableRename"
          :invalid="Boolean(nameError)"
          :aria-describedby="nameDescribedBy"
          autocomplete="off"
          @update:model-value="handleNameInput"
        />
        <Button
          v-if="canManage"
          type="submit"
          label="Save name"
          :loading="saving"
          :disabled="!isSaveEnabled"
        />
      </div>
      <small v-if="nameError" id="project-general-name-error" class="error-text" role="alert">{{ nameError }}</small>
      <small v-else-if="!canManage" id="project-general-name-permission" class="hint-text">
        Only team owners and admins can rename a project.
      </small>
      <Message v-if="error" severity="error" :closable="false" class="section-message">{{ error }}</Message>
      <Message v-if="success" severity="success" :closable="false" class="section-message">{{ success }}</Message>
    </form>

    <div class="field">
      <label for="project-general-slug">Project Slug</label>
      <small class="hint-text">
        Permanent identifier used in URLs, CLI sync commands, and pull request branch names.
      </small>
      <div class="readonly-row">
        <InputText id="project-general-slug" :model-value="projectSlug" readonly class="mono-input" />
        <Button
          type="button"
          :label="copiedField === 'slug' ? 'Copied' : 'Copy'"
          :aria-label="copiedField === 'slug' ? 'Project slug copied' : 'Copy project slug'"
          :icon="copiedField === 'slug' ? 'pi pi-check' : 'pi pi-copy'"
          severity="secondary"
          outlined
          @click="copyValue('slug', projectSlug)"
        />
      </div>
    </div>

    <div class="field">
      <label for="project-general-id">Project ID</label>
      <small class="hint-text">
        Immutable UUID used by the CLI (<code>--project</code>) and published CDN artifact paths.
      </small>
      <div class="readonly-row">
        <InputText id="project-general-id" :model-value="projectId" readonly class="mono-input" />
        <Button
          type="button"
          :label="copiedField === 'id' ? 'Copied' : 'Copy'"
          :aria-label="copiedField === 'id' ? 'Project ID copied' : 'Copy project ID'"
          :icon="copiedField === 'id' ? 'pi pi-check' : 'pi pi-copy'"
          severity="secondary"
          outlined
          @click="copyValue('id', projectId)"
        />
      </div>
    </div>

    <p v-if="copyStatusMessage" role="status" aria-live="polite" :class="copyFailed ? 'error-text' : 'sr-only'">
      {{ copyStatusMessage }}
    </p>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import { computed, onBeforeUnmount, ref } from "vue"
import { canSaveProjectName, normalizeProjectName } from "../../logic/lifecycle"

interface Props {
  projectName: string
  draftName: string
  projectSlug: string
  projectId: string
  canManage: boolean
  saving?: boolean
  disableRename?: boolean
  error?: string
  nameError?: string
  success?: string
}

const props = withDefaults(defineProps<Props>(), {
  saving: false,
  disableRename: false,
  error: "",
  nameError: "",
  success: "",
})

const emit = defineEmits<{
  "update:draftName": [value: string]
  rename: [name: string]
  "draft-change": []
}>()

const copiedField = ref<"slug" | "id" | null>(null)
const copyStatusMessage = ref("")
const copyFailed = ref(false)
let copyTimer: ReturnType<typeof setTimeout> | undefined

const handleNameInput = (value: string | undefined): void => {
  emit("update:draftName", value ?? "")
  emit("draft-change")
}

const nameDescribedBy = computed(() => {
  const ids = ["project-general-name-hint"]
  if (props.nameError) {
    ids.push("project-general-name-error")
  } else if (!props.canManage) {
    ids.push("project-general-name-permission")
  }
  return ids.join(" ")
})

const isSaveEnabled = computed(() =>
  canSaveProjectName({
    draft: props.draftName,
    currentName: props.projectName,
    canManage: props.canManage,
    saving: props.saving || props.disableRename,
  }),
)

const submit = (): void => {
  if (!isSaveEnabled.value) {
    return
  }
  emit("rename", normalizeProjectName(props.draftName))
}

const copyValue = async (field: "slug" | "id", value: string): Promise<void> => {
  if (copyTimer !== undefined) {
    clearTimeout(copyTimer)
  }
  const label = field === "slug" ? "Project slug" : "Project ID"
  try {
    await navigator.clipboard.writeText(value)
    copiedField.value = field
    copyFailed.value = false
    copyStatusMessage.value = `${label} copied to clipboard.`
    copyTimer = setTimeout(() => {
      copiedField.value = null
      copyStatusMessage.value = ""
    }, 2000)
  } catch {
    copiedField.value = null
    copyFailed.value = true
    copyStatusMessage.value = `Failed to copy ${label.toLowerCase()} to clipboard.`
    copyTimer = setTimeout(() => {
      copyStatusMessage.value = ""
      copyFailed.value = false
    }, 3500)
  }
}

onBeforeUnmount(() => {
  if (copyTimer !== undefined) {
    clearTimeout(copyTimer)
  }
})
</script>

<style scoped>
.general-section {
  display: flex;
  flex-direction: column;
  gap: 2.5rem;
}
.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}
.field + .field {
  border-top: 1px solid var(--p-content-border-color);
  padding-top: 2.5rem;
}
.field label {
  font-size: 1rem;
  font-weight: 500;
}
.hint-text {
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
  margin-bottom: 0.25rem;
}
.hint-text code {
  background: var(--p-content-hover-background);
  border-radius: var(--p-content-border-radius);
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  padding: 0.1rem 0.35rem;
}
.name-row,
.readonly-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.75rem;
}
.name-input,
.mono-input {
  width: min(100%, 26rem);
}
.mono-input {
  font-family: var(--font-mono);
  font-size: 0.875rem;
}
.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}
.section-message {
  margin-top: 0.25rem;
}
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
}
</style>
