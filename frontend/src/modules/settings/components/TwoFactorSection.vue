<template>
  <section class="page-section split" aria-labelledby="two-factor-authentication">
    <h2 id="two-factor-authentication">Two-factor authentication</h2>
    <div>
      <div class="section">
        <p class="description">
          <template v-if="isEnabled">
            Two-factor authentication is on. You need a code from your authenticator app to sign in.
          </template>
          <template v-else>Protect your account with a code from an authenticator app when you sign in.</template>
        </p>

        <form v-if="setup && !isEnabled" class="section" @submit.prevent="confirmSetup">
          <p class="description">Scan this QR code with your authenticator app, or enter the key by hand.</p>
          <img :src="qrCodeSource" alt="QR code for your authenticator app" class="qr-code" />
          <code class="secret-key">{{ setup.secretKey }}</code>
          <label for="two-factor-setup-code">Code from your app</label>
          <InputText
            id="two-factor-setup-code"
            v-model="code"
            class="code-input"
            inputmode="numeric"
            autocomplete="one-time-code"
            required
          />
          <div class="actions">
            <Button type="submit" label="Turn on" :loading="isBusy" :disabled="isBusy" />
            <Button type="button" label="Cancel" severity="secondary" text :disabled="isBusy" @click="cancelSetup" />
          </div>
        </form>

        <template v-if="recoveryCodes.length > 0">
          <p class="description">
            Save these recovery codes somewhere safe. Each one signs you in once if you lose your authenticator app.
          </p>
          <ul class="recovery-codes" aria-label="Recovery codes">
            <li v-for="recoveryCode in recoveryCodes" :key="recoveryCode">{{ recoveryCode }}</li>
          </ul>
        </template>

        <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

        <div v-if="isEnabled" class="actions">
          <Button
            v-if="recoveryCodes.length === 0"
            label="Show recovery codes"
            severity="secondary"
            :disabled="isBusy"
            @click="run(showRecoveryCodes)"
          />
          <Button
            v-else
            label="Generate new codes"
            severity="secondary"
            :disabled="isBusy"
            @click="run(replaceRecoveryCodes)"
          />
          <Button label="Turn off" severity="danger" outlined :disabled="isBusy" @click="run(turnOff)" />
        </div>
        <div v-else-if="!setup" class="actions">
          <Button
            label="Set up two-factor authentication"
            :loading="isBusy"
            :disabled="!hasPassword"
            @click="run(startSetup)"
          />
        </div>
        <small v-if="!hasPassword" class="description">Set a password first.</small>
      </div>
      <ConfirmPasswordDialog ref="passwordDialog" />
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, ref, useTemplateRef } from "vue"
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import { isApiError } from "../../../api"
import useAuthStore from "../../auth/stores/auth"
import {
  confirmTwoFactor,
  disableTwoFactor,
  discardTwoFactorSetup,
  enableTwoFactor,
  fetchRecoveryCodes,
  fetchTwoFactorSetup,
  regenerateRecoveryCodes,
} from "../api/security"
import ConfirmPasswordDialog from "./ConfirmPasswordDialog.vue"

const authStore = useAuthStore()
const passwordDialog = useTemplateRef("passwordDialog")

const setup = ref<{ svg: string; secretKey: string } | null>(null)
const recoveryCodes = ref<string[]>([])
const code = ref("")
const error = ref("")
const isBusy = ref(false)

const isEnabled = computed(() => Boolean(authStore.user?.two_factor_confirmed_at))
const hasPassword = computed(() => authStore.user?.has_password !== false)
const qrCodeSource = computed(() => `data:image/svg+xml,${encodeURIComponent(setup.value?.svg ?? "")}`)

const run = async (action: () => Promise<void>): Promise<void> => {
  error.value = ""
  isBusy.value = true

  try {
    if (await passwordDialog.value?.ensureConfirmed()) {
      await action()
    }
  } catch (error_) {
    error.value =
      isApiError(error_) && error_.response.status === 422
        ? (error_.data?.errors?.code?.[0] ?? "That code is not valid.")
        : "Unable to update two-factor authentication right now."
  } finally {
    isBusy.value = false
  }
}

const startSetup = async (): Promise<void> => {
  await discardTwoFactorSetup()
  await enableTwoFactor()
  setup.value = await fetchTwoFactorSetup()
}

const closeSetup = (): void => {
  setup.value = null
  code.value = ""
  error.value = ""
}

const cancelSetup = async (): Promise<void> => {
  closeSetup()

  try {
    await discardTwoFactorSetup()
  } catch {
    // The next setup discards it as well
  }
}

const showRecoveryCodes = async (): Promise<void> => {
  recoveryCodes.value = await fetchRecoveryCodes()
}

const confirmSetup = (): Promise<void> =>
  run(async () => {
    await confirmTwoFactor(code.value.replaceAll(/\s/g, ""))
    await authStore.fetchUser()
    closeSetup()
    await showRecoveryCodes()
  })

const replaceRecoveryCodes = async (): Promise<void> => {
  await regenerateRecoveryCodes()
  await showRecoveryCodes()
}

const turnOff = async (): Promise<void> => {
  await disableTwoFactor()
  recoveryCodes.value = []
  await authStore.fetchUser()
}
</script>

<style scoped>
.section {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 1.25rem;
}

.description {
  margin: 0;
  color: var(--p-text-muted-color);
}

.qr-code {
  width: 12rem;
  padding: 0.75rem;
  border-radius: var(--p-content-border-radius);
  background: #ffffff;
}

.secret-key {
  overflow-wrap: anywhere;
}

.code-input {
  width: 12rem;
}

.recovery-codes {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
  gap: 0.5rem 1.5rem;
  width: 100%;
  margin: 0;
  padding: 1rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  font-family: var(--font-mono);
  list-style: none;
}

.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
}
</style>
