<template>
  <AuthSplitCard>
    <template #title>Reset password</template>
    <template v-if="!missingParams && !authStore.statusMessage" #subtitle>Choose a new password for your account.</template>
    <!-- Missing token/email error -->
    <Message v-if="missingParams" severity="error" :closable="false" class="error-message">
      Invalid or missing reset link. Please request a new password reset.
      <div class="auth-link">
        <router-link to="/forgot-password">Request new reset link</router-link>
      </div>
    </Message>

    <!-- Success message -->
    <Message v-else-if="authStore.statusMessage" severity="success" :closable="false" class="status-message">
      {{ authStore.statusMessage }}
      <div class="auth-link">
        <router-link to="/login">Continue to login</router-link>
      </div>
    </Message>

    <!-- General error message -->
    <Message v-else-if="authStore.errors.message" severity="error" :closable="false" class="error-message">
      {{ authStore.errors.message[0] }}
    </Message>

    <Message v-if="wasSignedOut && !authStore.statusMessage && !authStore.isLoading" severity="warn" :closable="false" class="error-message">
      You were signed out, but your password has not been changed.
    </Message>

    <form v-if="!missingParams && !authStore.statusMessage" class="reset-password-form" @submit.prevent="handleSubmit">
      <div class="field">
        <label for="email">Email</label>
        <InputText id="email" v-model="email" type="email" autocomplete="email" readonly disabled />
        <small v-if="authStore.errors.email" class="error-text">
          {{ authStore.errors.email[0] }}
          <router-link to="/forgot-password">Request new reset link</router-link>
        </small>
      </div>

      <div class="field">
        <label for="password">New Password</label>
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
        <label for="password_confirmation">Confirm New Password</label>
        <Password
          inputId="password_confirmation"
          v-model="passwordConfirmation"
          :feedback="false"
          toggleMask
          autocomplete="new-password"
          :invalid="!!passwordMismatch || !!authStore.errors.password_confirmation"
          @input="authStore.clearErrors()"
        />
        <small v-if="passwordMismatch" class="error-text"> Passwords do not match </small>
        <small v-else-if="authStore.errors.password_confirmation" class="error-text">
          {{ authStore.errors.password_confirmation[0] }}
        </small>
      </div>

      <Button
        type="submit"
        :label="authStore.isLoading ? 'Resetting...' : 'Reset Password'"
        :loading="authStore.isLoading"
        :disabled="authStore.isLoading"
        class="submit-button"
      />

      <div class="auth-link">
        <router-link to="/login">Back to login</router-link>
      </div>
    </form>
  </AuthSplitCard>
</template>

<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import AuthSplitCard from './components/AuthSplitCard.vue'
import InputText from 'primevue/inputtext'
import Password from 'primevue/password'
import Button from 'primevue/button'
import Message from 'primevue/message'
import useAuthStore from './stores/auth'

const route = useRoute()
const authStore = useAuthStore()

const token = ref('')
const email = ref('')
const password = ref('')
const passwordConfirmation = ref('')
const missingParams = ref(false)
const wasSignedOut = ref(false)
const minimumPasswordLength = 8

// Client-side password match validation
const passwordMismatch = computed(() => passwordConfirmation.value.length > 0 && password.value !== passwordConfirmation.value)

onMounted(() => {
  // Extract token and email from URL query parameters
  const queryToken = route.query.token as string | undefined
  const queryEmail = route.query.email as string | undefined

  if (!queryToken || !queryEmail) {
    missingParams.value = true
    return
  }

  token.value = queryToken
  email.value = queryEmail
})

const handleSubmit = async (): Promise<void> => {
  // Check password match before submitting
  if (password.value !== passwordConfirmation.value) {
    return
  }

  // Check the length here too, so a password the server rejects does not sign the user out
  if (password.value.length < minimumPasswordLength) {
    authStore.errors = { password: [`The password must be at least ${minimumPasswordLength} characters.`] }
    return
  }

  try {
    // The reset endpoint only accepts signed-out requests
    if (authStore.isAuthenticated) {
      await authStore.logout()
      wasSignedOut.value = true
    }
    await authStore.resetPassword({
      token: token.value,
      email: email.value,
      password: password.value,
      passwordConfirmation: passwordConfirmation.value,
    })
    // Success - statusMessage will be displayed, then user can navigate to login
  } catch {
    // Error is already handled by the store
  }
}
</script>
