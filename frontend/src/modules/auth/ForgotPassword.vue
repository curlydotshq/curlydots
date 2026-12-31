<template>
  <AuthSplitCard>
    <template #title>Forgot password</template>
    <template #subtitle>Enter your email to receive a reset link.</template>
    <!-- Success message -->
    <Message v-if="authStore.statusMessage" severity="success" :closable="false" class="status-message">
      {{ authStore.statusMessage }}
    </Message>

    <!-- General error message -->
    <Message v-if="authStore.errors.message" severity="error" :closable="false" class="error-message">
      {{ authStore.errors.message[0] }}
    </Message>

    <form class="forgot-password-form" @submit.prevent="handleSubmit">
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

      <Button
        type="submit"
        :label="authStore.isLoading ? 'Sending...' : 'Send Reset Link'"
        :loading="authStore.isLoading"
        :disabled="authStore.isLoading"
        class="submit-button"
      />

      <div class="auth-link">
        <router-link :to="{ name: 'login', query: redirectQuery(route.query.redirect) }">Back to login</router-link>
      </div>
    </form>
  </AuthSplitCard>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useRoute } from 'vue-router'
import AuthSplitCard from './components/AuthSplitCard.vue'
import InputText from 'primevue/inputtext'
import Button from 'primevue/button'
import Message from 'primevue/message'
import { redirectQuery } from './logic/postLogin'
import useAuthStore from './stores/auth'

const route = useRoute()
const authStore = useAuthStore()

const email = ref('')

const handleSubmit = async (): Promise<void> => {
  try {
    await authStore.forgotPassword(email.value)
    // Success message is displayed via statusMessage
  } catch {
    // Error is already handled by the store
  }
}
</script>
