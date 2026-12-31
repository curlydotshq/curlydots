<template>
  <Dialog
    :visible="visible"
    modal
    header="Delete project"
    :closable="!loading"
    :style="{ width: '34rem', maxWidth: '95vw' }"
    @show="focusConfirmationInput"
    @update:visible="emit('update:visible', $event)"
  >
    <form id="delete-project-confirm-form" class="dialog-body" @submit.prevent="submit">
      <p id="delete-project-confirm-description" class="dialog-description">
        This will permanently delete <strong>{{ projectName }}</strong> and cannot be undone.
      </p>

      <ul class="impact-list">
        <li>All translation keys, translation values, and sync runs</li>
        <li>All QA findings, translation questions, and glossary entries</li>
        <li>Stored GitHub access tokens, webhook secrets, and project-scoped CLI tokens/sessions</li>
        <li>All published CDN translation files</li>
      </ul>

      <p class="dialog-note">Team AI usage and billing records will be kept for accounting.</p>

      <div class="confirm-field">
        <label for="delete-project-confirmation">
          Type <strong>{{ projectName }}</strong> to confirm
        </label>
        <InputText
          id="delete-project-confirmation"
          v-model="confirmationInput"
          class="w-full"
          :placeholder="projectName"
          :disabled="loading"
          :invalid="Boolean(error)"
          :aria-describedby="confirmationDescribedBy"
          autocomplete="off"
        />
      </div>

      <Message v-if="error" id="delete-project-confirm-error" severity="error" :closable="false">{{ error }}</Message>
    </form>

    <template #footer>
      <Button
        type="button"
        label="Cancel"
        severity="secondary"
        text
        :disabled="loading"
        @click="emit('update:visible', false)"
      />
      <Button
        type="submit"
        form="delete-project-confirm-form"
        label="Delete project"
        severity="danger"
        :loading="loading"
        :disabled="loading || !isConfirmed"
      />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import { computed, nextTick, ref, watch } from "vue"
import { matchesDeleteConfirmation } from "../../logic/lifecycle"

interface Props {
  visible: boolean
  projectName: string
  loading?: boolean
  error?: string
}

interface Emits {
  (event: "update:visible", value: boolean): void
  (event: "confirm"): void
}

const props = withDefaults(defineProps<Props>(), {
  loading: false,
  error: "",
})

const emit = defineEmits<Emits>()

const confirmationInput = ref("")

const focusConfirmationInput = async (): Promise<void> => {
  await nextTick()
  document.getElementById("delete-project-confirmation")?.focus()
}

watch(
  () => props.visible,
  () => {
    confirmationInput.value = ""
  },
)

const isConfirmed = computed(() => matchesDeleteConfirmation(confirmationInput.value, props.projectName))
const confirmationDescribedBy = computed(() =>
  props.error ? "delete-project-confirm-description delete-project-confirm-error" : "delete-project-confirm-description",
)

const submit = (): void => {
  if (props.loading || !isConfirmed.value) {
    return
  }
  emit("confirm")
}
</script>

<style scoped>
.dialog-body {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}
.dialog-description,
.dialog-note {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
  line-height: 1.45;
  margin: 0;
}
.impact-list {
  margin: 0;
  padding-left: 1.25rem;
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.confirm-field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}
.confirm-field label {
  font-size: 0.875rem;
}
.w-full {
  width: 100%;
}
</style>
