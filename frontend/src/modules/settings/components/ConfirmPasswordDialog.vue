<template>
  <Dialog
    :visible="visible"
    modal
    header="Confirm your password"
    :style="{ width: '26rem', maxWidth: '95vw' }"
    @update:visible="finish(false)"
  >
    <form id="confirm-password-form" class="confirm-form" @submit.prevent="submit">
      <label for="confirm-password-dialog-input">Password</label>
      <Password
        v-model="password"
        inputId="confirm-password-dialog-input"
        :feedback="false"
        toggleMask
        fluid
        autofocus
        autocomplete="current-password"
        :invalid="Boolean(error)"
      />
      <small v-if="error" class="error-text">{{ error }}</small>
    </form>
    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" text @click="finish(false)" />
      <Button
        type="submit"
        form="confirm-password-form"
        label="Confirm"
        :loading="isSubmitting"
        :disabled="isSubmitting || !password"
      />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { ref } from "vue"
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import Password from "primevue/password"
import { isApiError } from "../../../api"
import { confirmPassword, isPasswordConfirmed } from "../api/security"

const visible = ref(false)
const password = ref("")
const error = ref("")
const isSubmitting = ref(false)
let resolveRequest: ((confirmed: boolean) => void) | null = null

const finish = (confirmed: boolean): void => {
  visible.value = false
  password.value = ""
  resolveRequest?.(confirmed)
  resolveRequest = null
}

/**
 * Resolves to true once the password was confirmed recently enough for the
 * server to accept a sensitive change, or false when the user cancels.
 */
const ensureConfirmed = async (): Promise<boolean> => {
  if (await isPasswordConfirmed()) {
    return true
  }

  error.value = ""
  visible.value = true
  // oxlint-disable-next-line promise/avoid-new -- The answer comes from a later click, not from another promise
  return new Promise((resolve) => {
    resolveRequest = resolve
  })
}

const submit = async (): Promise<void> => {
  isSubmitting.value = true
  error.value = ""

  try {
    await confirmPassword(password.value)
    finish(true)
  } catch (error_) {
    const status = isApiError(error_) ? error_.response.status : null
    if (status === 422) {
      error.value = "Your password is incorrect."
    } else if (status === 429) {
      error.value = "Too many attempts. Please try again later."
    } else {
      error.value = "Unable to confirm your password right now."
    }
  } finally {
    isSubmitting.value = false
  }
}

defineExpose({ ensureConfirmed })
</script>

<style scoped>
.confirm-form {
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}
</style>
