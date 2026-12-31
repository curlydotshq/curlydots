<template>
  <Dialog
    :visible="visible"
    modal
    header="Delete team"
    :closable="!isDeleting"
    :style="{ width: '34rem', maxWidth: '95vw' }"
    @show="focusConfirmation"
    @update:visible="setVisible"
  >
    <form id="delete-team-form" class="dialog-body" @submit.prevent="submit">
      <p id="delete-team-description">
        This permanently deletes <strong>{{ team.name }}</strong> for all of its members, with every project,
        translation and published CDN file. It cannot be undone.
      </p>
      <div class="confirm-field">
        <label for="delete-team-confirmation">
          Type <strong>{{ team.name }}</strong> to confirm
        </label>
        <InputText
          id="delete-team-confirmation"
          v-model="confirmation"
          :disabled="isDeleting"
          :invalid="Boolean(error)"
          :aria-describedby="error ? 'delete-team-description delete-team-error' : 'delete-team-description'"
          autocomplete="off"
        />
      </div>
      <Message v-if="error" id="delete-team-error" severity="error" :closable="false">{{ error }}</Message>
    </form>
    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" text :disabled="isDeleting" @click="setVisible(false)" />
      <Button
        type="submit"
        form="delete-team-form"
        label="Delete team"
        severity="danger"
        :loading="isDeleting"
        :disabled="isDeleting || !isConfirmed"
      />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import { useToast } from "primevue/usetoast"
import { computed, nextTick, ref, watch } from "vue"

import { isApiError } from "../../../api"
import type { TeamData } from "../../../types/generated"
import { matchesDeleteConfirmation } from "../../projects/logic/lifecycle"
import { deleteTeam } from "../api/teams"
import useTeamExit from "../logic/useTeamExit"

const props = defineProps<{
  visible: boolean
  team: TeamData
}>()
const emit = defineEmits<{
  "update:visible": [value: boolean]
  failed: []
}>()

const toast = useToast()
const exitTeam = useTeamExit()
const confirmation = ref("")
const isDeleting = ref(false)
const error = ref("")
const isConfirmed = computed(() => matchesDeleteConfirmation(confirmation.value, props.team.name))

watch(
  () => props.visible,
  () => {
    confirmation.value = ""
    error.value = ""
  },
)

const focusConfirmation = async (): Promise<void> => {
  await nextTick()
  document.getElementById("delete-team-confirmation")?.focus()
}

const setVisible = (visible: boolean): void => {
  if (!isDeleting.value) {
    emit("update:visible", visible)
  }
}

const submit = async (): Promise<void> => {
  if (isDeleting.value || !isConfirmed.value) {
    return
  }
  const { id, slug, name } = props.team
  isDeleting.value = true
  error.value = ""
  try {
    await deleteTeam(slug, { expectedTeamId: id, confirmName: name })
  } catch (error_) {
    error.value = (isApiError(error_) && error_.data?.message) || "Failed to delete the team."
    emit("failed")
    return
  } finally {
    isDeleting.value = false
  }
  setVisible(false)
  toast.add({ summary: `${name} was deleted`, severity: "success", life: 3500 })
  await exitTeam(slug)
}
</script>

<style scoped>
.dialog-body,
.confirm-field {
  display: flex;
  flex-direction: column;
}
.dialog-body {
  gap: 1.25rem;
}
.confirm-field {
  gap: 0.5rem;
}
p {
  margin: 0;
}
</style>
