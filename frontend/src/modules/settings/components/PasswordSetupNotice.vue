<template>
  <Message severity="info" :closable="false" class="notice">
    <p>
      You sign in without a password. Set one to change your email address, manage connected accounts, or turn on
      two-factor authentication.
    </p>
    <p v-if="feedback">{{ feedback }}</p>
    <Button
      v-if="!isSent"
      label="Email me a link to set a password"
      size="small"
      :loading="isSending"
      :disabled="isSending"
      @click="send"
    />
  </Message>
</template>

<script setup lang="ts">
import { ref } from "vue"
import Button from "primevue/button"
import Message from "primevue/message"
import { isApiError } from "../../../api"
import { sendPasswordSetupLink } from "../api/security"

const isSending = ref(false)
const isSent = ref(false)
const feedback = ref("")

const send = async (): Promise<void> => {
  isSending.value = true

  try {
    await sendPasswordSetupLink()
    isSent.value = true
    feedback.value = "Check your inbox for the link. You will need to sign in again after setting your password."
  } catch (error) {
    feedback.value =
      isApiError(error) && error.response.status === 429
        ? "We just sent you a link. Please wait a minute before asking for another."
        : "Unable to send the link right now."
  } finally {
    isSending.value = false
  }
}
</script>

<style scoped>
.notice {
  margin-bottom: 1.25rem;
}

.notice p {
  margin: 0 0 0.75rem;
}
</style>
