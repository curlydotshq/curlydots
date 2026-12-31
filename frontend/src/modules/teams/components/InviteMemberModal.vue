<template>
  <Dialog
    :visible="props.visible"
    modal
    header="Invite member"
    :style="{ width: '30rem' }"
    @update:visible="emit('update:visible', $event)"
  >
    <form @submit.prevent="handleSubmit">
      <Message v-if="error" severity="error" :closable="false" class="error-message">
        {{ error }}
      </Message>

      <div class="field">
        <label for="invite-email">Email</label>
        <InputText
          id="invite-email"
          v-model="email"
          placeholder="teammate@example.com"
          type="email"
          class="w-full"
          autofocus
        />
      </div>

      <TeamRoleSelect id="invite-role" v-model="role" :billing-enabled="props.billingEnabled" />

      <p class="description">Invite a teammate by email. They'll appear as invited until they accept.</p>

      <div class="dialog-footer">
        <Button type="button" label="Cancel" severity="secondary" text @click="closeModal" />
        <Button
          type="submit"
          :label="isSubmitting ? 'Sending...' : 'Send invite'"
          :loading="isSubmitting"
          :disabled="isSubmitting"
        />
      </div>
    </form>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import { ref, watch } from "vue"

import type { StoreInvitationPayload } from "../api/members"
import type { AssignableTeamRole } from "../logic/roles"
import TeamRoleSelect from "./TeamRoleSelect.vue"

interface Props {
  visible: boolean
  invite: (payload: StoreInvitationPayload) => Promise<void>
  billingEnabled?: boolean
}

type Emits = (event: "update:visible", value: boolean) => void

const props = withDefaults(defineProps<Props>(), {
  billingEnabled: false,
})
const emit = defineEmits<Emits>()

const email = ref("")
const role = ref<AssignableTeamRole>("member")
const isSubmitting = ref(false)
const error = ref<string | null>(null)

watch(
  () => props.visible,
  (visible) => {
    if (visible) {
      email.value = ""
      role.value = "member"
      error.value = null
    }
  },
)

const closeModal = () => {
  emit("update:visible", false)
}

const handleSubmit = async () => {
  if (!email.value.trim()) {
    error.value = "Email is required."
    return
  }

  isSubmitting.value = true
  error.value = null

  try {
    await props.invite({
      email: email.value.trim(),
      role: role.value,
    })
    closeModal()
  } catch {
    error.value = "Failed to send invitation."
  } finally {
    isSubmitting.value = false
  }
}
</script>

<style scoped>
.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin-bottom: 1rem;
}

.field label {
  font-weight: 500;
  font-size: 0.9375rem;
}

.w-full {
  width: 100%;
}

.description {
  font-size: 0.9375rem;
  color: var(--p-text-muted-color);
  margin-bottom: 1.5rem;
}

.error-message {
  margin-bottom: 1rem;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}
</style>
