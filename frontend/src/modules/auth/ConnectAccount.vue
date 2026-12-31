<template>
  <AuthSplitCard :error-count="errorCount">
    <template #title>{{ pending ? `Connect ${pending.label}` : "Connect account" }}</template>
    <template v-if="pending" #subtitle>
      You already have a CurlyDots account. Enter its password once to sign in with {{ pending.label }} from now on.
    </template>

    <Message v-if="isExpired" severity="error" :closable="false" class="error-message">
      This connection attempt expired. Please sign in again.
    </Message>
    <Message v-if="authStore.errors.message" severity="error" :closable="false" class="error-message">
      {{ authStore.errors.message[0] }}
    </Message>

    <form v-if="pending" @submit.prevent="handleSubmit">
      <div class="field">
        <label for="email">Email</label>
        <InputText id="email" :modelValue="pending.email" type="email" autocomplete="username" readonly />
      </div>
      <div class="field">
        <label for="password">Password</label>
        <Password
          inputId="password"
          v-model="password"
          :feedback="false"
          toggleMask
          autofocus
          autocomplete="current-password"
          :invalid="!!passwordError"
          @input="authStore.clearErrors()"
        />
        <small v-if="passwordError" class="error-text">{{ passwordError }}</small>
      </div>

      <Button
        type="submit"
        :label="authStore.isLoading ? 'Connecting...' : 'Connect and sign in'"
        :loading="authStore.isLoading"
        :disabled="authStore.isLoading"
        class="submit-button"
      />

      <div class="auth-link">
        <router-link :to="{ name: 'forgot-password', query: redirectQuery(route.query.redirect) }">Forgot your password or never set one?</router-link>
      </div>
    </form>

    <div class="auth-link back-link">
      <router-link :to="{ name: 'login', query: redirectQuery(route.query.redirect) }">Sign in another way</router-link>
    </div>
  </AuthSplitCard>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from "vue"
import { useRoute, useRouter } from "vue-router"
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import Password from "primevue/password"
import { fetchSocialLoginState } from "./api/socialLogin"
import AuthSplitCard from "./components/AuthSplitCard.vue"
import { postLoginPath, redirectQuery } from "./logic/postLogin"
import { providerLabels } from "./logic/socialLogin"
import useAuthStore from "./stores/auth"

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const pending = ref<{ label: string; email: string } | null>(null)
const isExpired = ref(false)
const password = ref("")
const errorCount = ref(0)
const passwordError = computed(() => (authStore.errors.email ?? authStore.errors.password)?.[0])

onMounted(async () => {
  authStore.clearErrors()

  try {
    const state = await fetchSocialLoginState()
    if (state.pending_provider && state.pending_email) {
      pending.value = { label: providerLabels[state.pending_provider], email: state.pending_email }
    }
  } finally {
    isExpired.value = pending.value === null
  }
})

const handleSubmit = async (): Promise<void> => {
  if (!pending.value) {
    return
  }

  try {
    const needsTwoFactorCode = await authStore.login({
      email: pending.value.email,
      password: password.value,
      connectProvider: true,
    })
    if (needsTwoFactorCode) {
      await router.push({ name: "two-factor-challenge", query: redirectQuery(route.query.redirect) })
      return
    }
    await router.push(await postLoginPath(route.query.redirect, authStore))
  } catch {
    errorCount.value++
  }
}
</script>

<style scoped>
.back-link {
  margin-top: 1.25rem;
}
</style>
