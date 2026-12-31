<template>
  <Dialog
    :visible="visible"
    modal
    header="Leave team"
    :closable="!isLeaving"
    :style="{ width: '28rem', maxWidth: '95vw' }"
    @update:visible="setVisible"
  >
    <div class="dialog-body">
      <p>
        You will lose access to <strong>{{ teamName }}</strong> and all of its projects immediately. CLI and API tokens
        you created for this team stop working.
      </p>
      <p>To come back, you need a new invitation.</p>
      <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
    </div>
    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" text :disabled="isLeaving" @click="setVisible(false)" />
      <Button
        type="button"
        label="Leave team"
        severity="danger"
        :loading="isLeaving"
        :disabled="isLeaving"
        @click="leave"
      />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import Message from "primevue/message"
import { useToast } from "primevue/usetoast"
import { ref } from "vue"

import { isApiError } from "../../../api"
import { leaveTeam } from "../api/teams"
import useTeamExit from "../logic/useTeamExit"

const props = defineProps<{
  visible: boolean
  teamSlug: string
  teamName: string
}>()
const emit = defineEmits<{
  "update:visible": [value: boolean]
}>()

const toast = useToast()
const exitTeam = useTeamExit()
const isLeaving = ref(false)
const error = ref("")

const setVisible = (visible: boolean): void => {
  if (isLeaving.value) {
    return
  }
  error.value = ""
  emit("update:visible", visible)
}

const leave = async (): Promise<void> => {
  const { teamSlug, teamName } = props
  isLeaving.value = true
  error.value = ""
  try {
    await leaveTeam(teamSlug)
  } catch (error_) {
    error.value = (isApiError(error_) && error_.data?.message) || "Failed to leave the team."
    return
  } finally {
    isLeaving.value = false
  }
  setVisible(false)
  toast.add({ summary: `You left ${teamName}`, severity: "success", life: 3500 })
  await exitTeam(teamSlug)
}
</script>

<style scoped>
.dialog-body {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}
p {
  margin: 0;
}
</style>
