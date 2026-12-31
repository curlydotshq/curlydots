<template>
  <AuthSplitCard :error-count="errorCount">
    <template #title>Two-factor authentication</template>
    <template #subtitle>
      {{ useRecoveryCode ? "Enter one of your recovery codes." : "Enter the code from your authenticator app." }}
    </template>
    <Message v-if="authStore.errors.message" severity="error" :closable="false" class="error-message">
      {{ authStore.errors.message[0] }}
    </Message>

    <form @submit.prevent="handleSubmit">
      <div class="field">
        <label for="two-factor-code">{{ useRecoveryCode ? "Recovery code" : "Authentication code" }}</label>
        <InputText
          id="two-factor-code"
          :key="String(useRecoveryCode)"
          v-model="code"
          :inputmode="useRecoveryCode ? 'text' : 'numeric'"
          :autocomplete="useRecoveryCode ? 'off' : 'one-time-code'"
          required
          autofocus
          :invalid="!!codeError"
          @input="authStore.clearErrors()"
        />
        <small v-if="codeError" class="error-text">{{ codeError }}</small>
      </div>

      <Button
        type="submit"
        :label="authStore.isLoading ? 'Verifying...' : 'Verify'"
        :loading="authStore.isLoading"
        :disabled="authStore.isLoading"
        class="submit-button"
      />
      <Button
        type="button"
        :label="useRecoveryCode ? 'Use an authentication code' : 'Use a recovery code'"
        severity="secondary"
        text
        @click="toggleMode"
      />

      <div class="auth-link">
        <router-link :to="{ name: 'login', query: redirectQuery(route.query.redirect) }">Back to login</router-link>
      </div>
    </form>
  </AuthSplitCard>
</template>

<script setup lang="ts">
import { computed, ref } from "vue"
import { useRoute, useRouter } from "vue-router"
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import AuthSplitCard from "./components/AuthSplitCard.vue"
import { postLoginPath, redirectQuery } from "./logic/postLogin"
import useAuthStore from "./stores/auth"

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const code = ref("")
const useRecoveryCode = ref(false)
const errorCount = ref(0)
const codeError = computed(() => (authStore.errors.code ?? authStore.errors.recovery_code)?.[0])

const toggleMode = (): void => {
  useRecoveryCode.value = !useRecoveryCode.value
  code.value = ""
  authStore.clearErrors()
}

const handleSubmit = async (): Promise<void> => {
  const value = code.value.trim()

  try {
    await authStore.completeTwoFactorChallenge(
      useRecoveryCode.value ? { recovery_code: value } : { code: value.replaceAll(/\s/g, "") },
    )
    await router.push(await postLoginPath(route.query.redirect, authStore))
  } catch {
    errorCount.value++
  }
}
</script>
