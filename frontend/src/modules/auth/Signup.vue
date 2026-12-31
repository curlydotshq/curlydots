<template>
  <AuthSplitCard :waving="isWaving" :error-count="errorCount">
    <template #title>Sign up</template>
    <template #subtitle>Create your CurlyDots account.</template>
    <!-- General error message -->
    <Message v-if="authStore.errors.message" severity="error" :closable="false" class="error-message">
      {{ authStore.errors.message[0] }}
    </Message>

    <form class="signup-form" @submit.prevent="handleSubmit" @invalid.capture="errorCount++">
      <div class="field">
        <label for="name">Name</label>
        <InputText
          id="name"
          v-model="name"
          type="text"
          autocomplete="name"
          placeholder="Your name"
          :invalid="!!authStore.errors.name"
          @input="authStore.clearErrors()"
        />
        <small v-if="authStore.errors.name" class="error-text">
          {{ authStore.errors.name[0] }}
        </small>
      </div>

      <div class="field">
        <label for="email">Email</label>
        <InputText
          id="email"
          v-model="email"
          type="email"
          autocomplete="email"
          placeholder="you@example.com"
          :invalid="!!authStore.errors.email"
          @input="authStore.clearErrors()"
        />
        <small v-if="authStore.errors.email" class="error-text">
          {{ authStore.errors.email[0] }}
        </small>
      </div>

      <div class="field">
        <label for="password">Password</label>
        <Password
          inputId="password"
          v-model="password"
          :feedback="true"
          toggleMask
          autocomplete="new-password"
          :invalid="!!authStore.errors.password"
          @input="authStore.clearErrors()"
        />
        <small v-if="authStore.errors.password" class="error-text">
          {{ authStore.errors.password[0] }}
        </small>
      </div>

      <div class="field">
        <label for="password_confirmation">Confirm Password</label>
        <Password
          inputId="password_confirmation"
          v-model="passwordConfirmation"
          :feedback="false"
          toggleMask
          autocomplete="new-password"
          :invalid="!!confirmationError || !!authStore.errors.password_confirmation"
          :inputProps="{ 'aria-describedby': confirmationError ? 'password_confirmation_error' : undefined }"
          @input="authStore.clearErrors()"
        />
        <small v-if="confirmationError" id="password_confirmation_error" class="error-text">{{ confirmationError }}</small>
        <small v-else-if="authStore.errors.password_confirmation" class="error-text">
          {{ authStore.errors.password_confirmation[0] }}
        </small>
      </div>

      <Button
        type="submit"
        :label="authStore.isLoading ? 'Creating account...' : 'Create account'"
        :loading="authStore.isLoading"
        :disabled="authStore.isLoading"
        class="submit-button"
      />

      <SocialLoginButtons />

      <div class="auth-link">
        Already have an account?
        <router-link :to="{ name: 'login', query: redirectQuery(route.query.redirect) }">Sign in</router-link>
      </div>
    </form>
  </AuthSplitCard>
</template>

<script setup lang="ts">
import { ref, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AuthSplitCard from './components/AuthSplitCard.vue'
import SocialLoginButtons from './components/SocialLoginButtons.vue'
import InputText from 'primevue/inputtext'
import Password from 'primevue/password'
import Button from 'primevue/button'
import Message from 'primevue/message'
import { postLoginPath, redirectQuery } from './logic/postLogin'
import useAuthStore from './stores/auth'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const name = ref('')
const email = ref('')
const errorCount = ref(0)
const isWaving = computed(() => email.value.trim().includes("@"))
const password = ref('')
const passwordConfirmation = ref('')

const wasSubmitted = ref(false)
// An empty confirmation is only an error once the form was sent.
const confirmationError = computed(() => {
  if (password.value === passwordConfirmation.value) {
    return null
  }
  if (passwordConfirmation.value === '') {
    return wasSubmitted.value ? 'Please repeat your password.' : null
  }
  return 'Passwords do not match'
})

const handleSubmit = async (): Promise<void> => {
  wasSubmitted.value = true
  if (confirmationError.value) {
    errorCount.value++
    document.querySelector<HTMLElement>('#password_confirmation')?.focus()
    return
  }

  try {
    await authStore.register({
      name: name.value,
      email: email.value,
      password: password.value,
      passwordConfirmation: passwordConfirmation.value,
    })
    await router.push(await postLoginPath(route.query.redirect, authStore))
  } catch {
    errorCount.value++
  }
}
</script>
