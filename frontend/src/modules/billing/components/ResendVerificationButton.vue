<template>
  <div class="resend">
    <Button
      label="Send email again"
      size="small"
      severity="secondary"
      :loading="isSending"
      :disabled="isSending"
      @click="send"
    />
    <small role="status">{{ feedback }}</small>
  </div>
</template>

<script setup lang="ts">
import { useQueryClient } from "@tanstack/vue-query"
import Button from "primevue/button"
import { ref } from "vue"
import { isApiError } from "../../../api"
import { sendVerificationEmail } from "../api/starterCredit"

const queryClient = useQueryClient()
const isSending = ref(false)
const feedback = ref("")

const send = async (): Promise<void> => {
  isSending.value = true
  feedback.value = ""

  try {
    await sendVerificationEmail()
    feedback.value = "Sent. Check your spam folder too."
    // Nothing is sent when the address was confirmed in the meantime.
    void queryClient.invalidateQueries({ queryKey: ["starter-credit"] })
  } catch (error) {
    feedback.value =
      isApiError(error) && error.response.status === 429
        ? "We just sent you several emails. Please wait a minute."
        : "Unable to send the email right now."
  } finally {
    isSending.value = false
  }
}
</script>

<style scoped>
.resend {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.375rem;
}
small {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
small:empty {
  display: none;
}
</style>
