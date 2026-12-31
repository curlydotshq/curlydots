<template>
  <form class="key-form" @submit.prevent="handleSubmit">
    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

    <div class="field">
      <label for="ai-key-provider">Provider</label>
      <Select
        id="ai-key-provider"
        v-model="provider"
        :options="props.providers"
        option-label="label"
        option-value="id"
        :disabled="isSubmitting"
      />
    </div>

    <div class="field">
      <span v-if="pin" class="field-label">API key</span>
      <label v-else for="ai-key-value">API key</label>
      <iframe
        v-if="pin"
        ref="frame"
        :src="`${inputOrigin}/vault-input.html`"
        title="API key"
        sandbox="allow-scripts allow-same-origin"
        referrerpolicy="no-referrer"
        :inert="isSubmitting"
        @load="initializeInput"
      />
      <!--
        A text field that hides its characters, not a password field: browsers offer to
        save password fields, and spell checkers can send what is typed to a server.
      -->
      <InputText
        v-else
        id="ai-key-value"
        v-model="apiKey"
        type="text"
        class="masked-input"
        name="curlydots-provider-key"
        placeholder="Paste the key"
        autocomplete="off"
        autocapitalize="off"
        autocorrect="off"
        spellcheck="false"
        data-1p-ignore
        data-lpignore="true"
        data-bwignore
        data-form-type="other"
        :disabled="isSubmitting"
        :invalid="!!error"
      />
      <small>It is checked with {{ providerLabel }}, stored encrypted and never shown again.</small>
    </div>

    <div class="form-actions">
      <Button
        v-if="props.cancellable"
        type="button"
        label="Cancel"
        severity="secondary"
        text
        :disabled="isSubmitting"
        @click="emit('cancel')"
      />
      <Button
        type="submit"
        :label="isSubmitting ? 'Checking the key…' : 'Check and save key'"
        icon="pi pi-lock"
        :loading="isSubmitting"
        :disabled="isSubmitting || !ready"
      />
    </div>
  </form>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import Select from "primevue/select"
import { computed, onBeforeUnmount, onMounted, ref } from "vue"

import type { StoreAiProviderKeyPayload } from "../api/aiProviderKey"
import { isEncryptedKey } from "../logic/aiKeyVault"
import { keyInputProblem } from "../logic/aiProviderKey"
import { trustedMessage } from "../logic/vaultOrigin"

const props = defineProps<{
  vaultTeamId: string
  providers: {
    id: string
    label: string
  }[]
  initialProvider: string | null
  cancellable: boolean
  /** Resolves when the key was stored; rejects with an Error whose message is shown. */
  save: (payload: StoreAiProviderKeyPayload) => Promise<void>
}>()
const emit = defineEmits<{
  cancel: []
}>()

const provider = ref(props.initialProvider ?? props.providers[0]?.id ?? "")
const pin = import.meta.env.VITE_VAULT_PUBLIC_KEY
const inputOrigin = import.meta.env.VITE_VAULT_INPUT_ORIGIN
const frame = ref<HTMLIFrameElement | null>(null)
const ready = ref(!pin)
let pending: string | null = null
let timeout: number | undefined
// Only the self-hosted legacy form has a local API key field.
const apiKey = ref("")
const isSubmitting = ref(false)
const error = ref<string | null>(null)

const providerLabel = computed(
  () => props.providers.find((option) => option.id === provider.value)?.label ?? "the provider",
)

const save = async (value: string): Promise<void> => {
  try {
    await props.save({
      provider: provider.value,
      api_key: value,
    })
  } catch (error_) {
    error.value = error_ instanceof Error ? error_.message : "The key could not be saved. Try again."
  } finally {
    isSubmitting.value = false
  }
}

const unavailable = (): void => {
  ready.value = false
  isSubmitting.value = false
  pending = null
  error.value = "The secure key input is unavailable. Reload the page and try again."
}

const initializeInput = (): void => {
  ready.value = false
  frame.value?.contentWindow?.postMessage({ type: "vault-init", teamId: props.vaultTeamId, pin }, inputOrigin)
}

const handleSubmit = (): void => {
  if (isSubmitting.value || !ready.value) {
    return
  }
  error.value = null
  if (pin) {
    pending = crypto.randomUUID()
    isSubmitting.value = true
    timeout = globalThis.setTimeout(unavailable, 10_000)
    frame.value?.contentWindow?.postMessage(
      { type: "vault-encrypt", id: pending, provider: provider.value },
      inputOrigin,
    )
    return
  }
  const value = apiKey.value.trim()
  apiKey.value = ""
  error.value = keyInputProblem(value)
  if (!error.value) {
    isSubmitting.value = true
    void save(value)
  }
}

const receive = (event: MessageEvent): void => {
  if (!trustedMessage(event, frame.value?.contentWindow ?? null, inputOrigin)) {
    return
  }
  const message = event.data
  if (message?.type === "vault-ready") {
    globalThis.clearTimeout(timeout)
    error.value = null
    ready.value = true
  } else if (message?.type === "vault-unavailable") {
    unavailable()
  } else if (message?.type === "vault-submit") {
    handleSubmit()
  } else if (pending && message?.id === pending) {
    globalThis.clearTimeout(timeout)
    pending = null
    if (message.type === "vault-result" && isEncryptedKey(message.ciphertext)) {
      void save(message.ciphertext)
    } else {
      isSubmitting.value = false
      error.value =
        message.type === "vault-error" && typeof message.problem === "string"
          ? message.problem
          : "The key could not be encrypted. Try again."
    }
  }
}

onMounted(() => {
  if (pin) {
    window.addEventListener("message", receive)
    timeout = globalThis.setTimeout(unavailable, 10_000)
  }
})

onBeforeUnmount(() => {
  window.removeEventListener("message", receive)
  globalThis.clearTimeout(timeout)
  apiKey.value = ""
})
</script>

<style scoped>
.key-form {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  max-width: 34rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.field label,
.field-label {
  font-weight: 500;
  font-size: 0.9375rem;
}

.field small {
  color: var(--p-text-muted-color);
}

iframe {
  width: 100%;
  height: 2.875rem;
  border: none;
  border-radius: var(--p-content-border-radius);
}

.masked-input {
  -webkit-text-security: disc;
  font-family: var(--font-mono);
}

.form-actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}
</style>
