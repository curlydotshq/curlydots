<template>
  <section v-if="providers.length > 0" class="page-section split" aria-labelledby="connected-accounts">
    <h2 id="connected-accounts">Connected accounts</h2>
    <div>
      <Message v-if="error" severity="error" :closable="false" class="error">{{ error }}</Message>
      <ul class="accounts">
        <li v-for="provider in providers" :key="provider">
          <i :class="`pi pi-${provider}`" aria-hidden="true" />
          <span class="name">{{ providerLabels[provider] }}</span>
          <span class="status">{{ connected.includes(provider) ? "Connected" : "Not connected" }}</span>
          <Button
            :label="connected.includes(provider) ? 'Disconnect' : 'Connect'"
            :aria-label="`${connected.includes(provider) ? 'Disconnect' : 'Connect'} ${providerLabels[provider]}`"
            severity="secondary"
            size="small"
            outlined
            :disabled="isBusy || !hasPassword"
            @click="toggle(provider)"
          />
        </li>
      </ul>
      <small v-if="!hasPassword" class="status">Set a password first to change these.</small>
      <ConfirmPasswordDialog ref="passwordDialog" />
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, useTemplateRef } from "vue"
import { useRoute } from "vue-router"
import Button from "primevue/button"
import Message from "primevue/message"
import { fetchSocialLoginState } from "../../auth/api/socialLogin"
import { providerLabels, socialErrorMessage } from "../../auth/logic/socialLogin"
import type { SocialProvider } from "../../auth/logic/socialLogin"
import useAuthStore from "../../auth/stores/auth"
import { disconnectAccount, fetchConnectedAccounts, startConnectingAccount } from "../api/security"
import ConfirmPasswordDialog from "./ConfirmPasswordDialog.vue"

const route = useRoute()
const authStore = useAuthStore()
const passwordDialog = useTemplateRef("passwordDialog")

const providers = ref<SocialProvider[]>([])
const connected = ref<SocialProvider[]>([])
const isBusy = ref(false)
const error = ref(socialErrorMessage(route.query.social_error))
const hasPassword = computed(() => authStore.user?.has_password !== false)

onMounted(async () => {
  try {
    const [state, connectedProviders] = await Promise.all([fetchSocialLoginState(), fetchConnectedAccounts()])
    connected.value = connectedProviders
    providers.value = [...new Set([...state.providers, ...connectedProviders])]
  } catch {
    // The section stays hidden when the accounts cannot be loaded
  }
})

const toggle = async (provider: SocialProvider): Promise<void> => {
  error.value = null
  isBusy.value = true

  try {
    if (!(await passwordDialog.value?.ensureConfirmed())) {
      return
    }
    if (connected.value.includes(provider)) {
      await disconnectAccount(provider)
      connected.value = connected.value.filter((item) => item !== provider)
    } else {
      globalThis.location.assign(await startConnectingAccount(provider))
    }
  } catch {
    error.value = "Unable to update your connected accounts right now."
  } finally {
    isBusy.value = false
  }
}
</script>

<style scoped>
.accounts {
  margin: 0;
  padding: 0;
  list-style: none;
}

.accounts li {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.875rem 0;
}

.accounts li + li {
  border-top: 1px solid var(--p-content-border-color);
}

.accounts li:first-child {
  padding-top: 0;
}

.name {
  font-weight: 500;
}

.status {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}

.accounts .p-button {
  margin-left: auto;
}

.error {
  margin-bottom: 1rem;
}
</style>
