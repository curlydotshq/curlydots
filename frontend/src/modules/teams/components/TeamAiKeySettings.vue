<template>
  <div class="settings">
    <div v-if="isLoading" class="page-state">
      <ProgressSpinner />
    </div>

    <div v-else-if="loadError" class="page-state" role="alert">
      <p>{{ loadError }}</p>
      <Button label="Retry" severity="secondary" @click="load" />
    </div>

    <template v-else-if="settings">
      <Message v-if="settings.key?.status === 'rejected'" severity="error" :closable="false">
        {{ settings.key.provider_label }} rejected this key{{
          settings.key.rejected_at ? ` on ${formatDate(settings.key.rejected_at)}` : ""
        }}. Your team's AI translations are paused until the owner replaces or removes it.
      </Message>
      <Message v-else-if="settings.key && !settings.entitled" severity="warn" :closable="false">
        Your team's plan no longer includes using your own AI provider key. The key is kept but not used, and your
        team's AI translations are paused until the plan includes it again or the owner removes the key.
      </Message>

      <fieldset>
        <legend>AI API key</legend>
        <p class="empty">
          Run your team's AI translations through CurlyDots, or on your own OpenAI, Anthropic or Google Gemini account.
        </p>
        <div v-for="option in keySources" :key="option.value" class="source">
          <RadioButton
            v-model="keySource"
            :input-id="`key-source-${option.value}`"
            name="key-source"
            :value="option.value"
            :disabled="!settings.can_manage || isSaving"
          />
          <label :for="`key-source-${option.value}`">{{ option.label }}</label>
        </div>
        <small v-if="!settings.can_manage" class="empty">Only the team owner can change this.</small>
        <small v-else-if="keySource === 'own' && !settings.key" class="empty"
          >Your team keeps using CurlyDots until you save a key.</small
        >
      </fieldset>

      <template v-if="settings.key || keySource === 'own'">
        <section v-if="settings.key" aria-labelledby="current-key-heading">
          <h2 id="current-key-heading">Current key</h2>
          <div class="block">
            <div class="key-row">
              <div>
                <h3>{{ settings.key.provider_label }}</h3>
                <code class="masked-key" :aria-label="`Key ending in ${settings.key.key_hint}`">{{
                  maskedKey(settings.key.key_hint)
                }}</code>
              </div>
              <Tag :value="status.label" :severity="status.severity" />
            </div>
            <dl class="facts">
              <div>
                <dt>Added</dt>
                <dd>
                  {{ formatDate(settings.key.added_at)
                  }}{{ settings.key.added_by ? ` by ${settings.key.added_by}` : "" }}
                </dd>
              </div>
              <div>
                <dt>Last used</dt>
                <dd>{{ settings.key.last_used_at ? formatDate(settings.key.last_used_at) : "Not used yet" }}</dd>
              </div>
            </dl>
            <div v-if="settings.can_manage" class="card-actions">
              <Button
                v-if="!isReplacing"
                label="Replace key"
                icon="pi pi-refresh"
                severity="secondary"
                outlined
                :disabled="blocker !== null"
                @click="isReplacing = true"
              />
              <Button
                label="Remove key"
                icon="pi pi-trash"
                severity="danger"
                text
                :disabled="isSaving"
                @click="showRemoveDialog = true"
              />
            </div>
          </div>
        </section>

        <section v-if="settings.key" aria-labelledby="model-heading">
          <h2 id="model-heading">Model</h2>
          <AiModelForm
            v-if="canChooseModel"
            :key="`${teamSlug}:${settings.key.provider}:${settings.key.added_at}`"
            :provider-label="settings.key.provider_label"
            :model="settings.key.model"
            :default-model="settings.key.default_model"
            :load="(signal) => fetchAiModels(teamSlug, signal)"
            :save="saveModel"
          />
          <p v-else class="model">
            <code>{{ settings.key.model ?? settings.key.default_model }}</code>
            <span class="empty">{{ settings.key.model ? "Chosen by the team owner" : "CurlyDots default" }}</span>
          </p>
        </section>

        <section v-if="!settings.key || isReplacing" aria-labelledby="add-key-heading">
          <h2 id="add-key-heading">{{ settings.key ? "Replace the key" : "Add your key" }}</h2>
          <Message v-if="blocker" :severity="blocker === 'not-owner' ? 'info' : 'warn'" :closable="false">
            {{ blockerMessages[blocker] }}
          </Message>
          <AiProviderKeyForm
            v-else
            :vault-team-id="settings.vault_team_id"
            :providers="settings.providers"
            :initial-provider="settings.key?.provider ?? null"
            :cancellable="isReplacing"
            :save="save"
            @cancel="isReplacing = false"
          />
        </section>

        <section aria-labelledby="protection-heading">
          <h2 id="protection-heading">How your key is protected</h2>
          <ul class="protection">
            <li>
              <i class="pi pi-eye-slash" aria-hidden="true" />
              <span
                >It is never shown again after saving, to you or to anyone else. Only its last four characters stay
                readable.</span
              >
            </li>
            <li>
              <i class="pi pi-lock" aria-hidden="true" />
              <span>It is encrypted with AES-256 before it is stored, with a key kept outside the database.</span>
            </li>
            <li>
              <i class="pi pi-send" aria-hidden="true" />
              <span
                >It is sent only to the provider you choose, to list your models and run your team's AI requests.</span
              >
            </li>
            <li v-if="settings.post_quantum_connection === true">
              <i class="pi pi-shield" aria-hidden="true" />
              <span>Your browser's connection to CurlyDots uses post-quantum key exchange.</span>
            </li>
            <li>
              <i class="pi pi-wallet" aria-hidden="true" />
              <span
                >Create a key only for CurlyDots and give it a spending limit, so you can revoke it at any time without
                affecting anything else.</span
              >
            </li>
          </ul>
        </section>
      </template>
    </template>

    <Dialog
      v-model:visible="showRemoveDialog"
      modal
      header="Remove key"
      :closable="!isRemoving"
      :close-on-escape="!isRemoving"
      :style="{ width: '28rem' }"
    >
      <p class="dialog-description">
        Remove the <strong>{{ settings?.key?.provider_label }}</strong> key? CurlyDots deletes its encrypted copy and
        your team's AI requests run on the CurlyDots key again. Batches still running on this key are dropped here and
        their translations are requested again. If you no longer need the key, also revoke it at
        {{ settings?.key?.provider_label }}.
      </p>
      <template #footer>
        <div class="dialog-footer">
          <Button label="Cancel" severity="secondary" text :disabled="isRemoving" @click="showRemoveDialog = false" />
          <Button label="Remove key" severity="danger" :loading="isRemoving" :disabled="isRemoving" @click="remove" />
        </div>
      </template>
    </Dialog>
  </div>
</template>

<script setup lang="ts">
import { useQueryClient } from "@tanstack/vue-query"
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import Message from "primevue/message"
import ProgressSpinner from "primevue/progressspinner"
import RadioButton from "primevue/radiobutton"
import Tag from "primevue/tag"
import { useToast } from "primevue/usetoast"
import { computed, onBeforeUnmount, ref, watch } from "vue"
import { useRoute } from "vue-router"

import { isApiError } from "../../../api"
import type { TeamAiProviderKeySettingsData } from "../../../types/generated"
import { invalidateTeamBillingStatus } from "../../billing/logic/useTeamBillingStatus"
import {
  fetchAiModels,
  fetchAiProviderKey,
  removeAiProviderKey,
  storeAiProviderKey,
  updateAiModel,
} from "../api/aiProviderKey"
import type { StoreAiProviderKeyPayload } from "../api/aiProviderKey"
import { VaultError } from "../logic/aiKeyVault"
import {
  blockerMessages,
  formBlocker,
  keyStatus,
  maskedKey,
  requestForTeam,
  submissionError,
} from "../logic/aiProviderKey"
import AiModelForm from "./AiModelForm.vue"
import AiProviderKeyForm from "./AiProviderKeyForm.vue"

const route = useRoute()
const toast = useToast()
const queryClient = useQueryClient()

const settings = ref<TeamAiProviderKeySettingsData | null>(null)
const isLoading = ref(false)
const loadError = ref<string | null>(null)
const isReplacing = ref(false)
const showRemoveDialog = ref(false)
const isRemoving = ref(false)
const isSaving = ref(false)
const keySources = [
  { value: "curlydots", label: "CurlyDots" },
  { value: "own", label: "Use my own AI API key" },
] as const
const keySource = ref<(typeof keySources)[number]["value"]>("curlydots")
let requests = new AbortController()
onBeforeUnmount(() => requests.abort())

const teamSlug = computed(() => (typeof route.params.teamSlug === "string" ? route.params.teamSlug : ""))
const blocker = computed(() => (settings.value ? formBlocker(settings.value) : null))
const canChooseModel = computed(
  () => settings.value?.can_manage && settings.value.entitled && settings.value.key?.status === "active",
)
const status = computed(() =>
  keyStatus(
    settings.value?.key ?? {
      status: "active",
    },
    settings.value?.entitled ?? true,
  ),
)

/** A stored key is always the one in use, so going back to CurlyDots means removing it. */
watch(settings, (current) => {
  keySource.value = current?.key ? "own" : "curlydots"
})
watch(keySource, (source) => {
  if (source === "curlydots" && settings.value?.key) {
    showRemoveDialog.value = true
  }
})
watch(showRemoveDialog, (visible) => {
  if (!visible && settings.value?.key) {
    keySource.value = "own"
  }
})

const dateFormat = new Intl.DateTimeFormat(undefined, {
  dateStyle: "medium",
  timeStyle: "short",
})
const formatDate = (iso: string): string => dateFormat.format(new Date(iso))

const load = async (): Promise<void> => {
  requests.abort()
  if (!teamSlug.value) {
    return
  }
  requests = new AbortController()
  const { signal } = requests
  isLoading.value = true
  loadError.value = null
  settings.value = null
  isReplacing.value = false
  showRemoveDialog.value = false
  isRemoving.value = false
  isSaving.value = false

  try {
    const response = await fetchAiProviderKey(teamSlug.value, signal)
    if (!signal.aborted) {
      settings.value = response.data
    }
  } catch (error) {
    if (!signal.aborted) {
      loadError.value = error instanceof VaultError ? error.message : "Failed to load the AI provider key settings."
    }
  } finally {
    if (!signal.aborted) {
      isLoading.value = false
    }
  }
}

/**
 * Errors are turned into a message here and never logged: the failed request holds the key.
 * An answer that arrives after the page moved to another team belongs to that other
 * team's key and is dropped.
 */
const save = async (payload: StoreAiProviderKeyPayload): Promise<void> => {
  const current = settings.value
  if (!current) {
    return
  }
  const { signal } = requests
  isSaving.value = true
  const outcome = await requestForTeam(
    () => teamSlug.value,
    (team) => storeAiProviderKey(team, payload, { settings: current, signal }),
  )
  if (outcome.stale || signal.aborted) {
    return
  }
  isSaving.value = false
  if ("error" in outcome) {
    const { error } = outcome
    if (error instanceof VaultError) {
      throw error
    }
    throw new Error(
      isApiError(error)
        ? submissionError(error.response.status, current.vault_public_key === null ? error.data : undefined)
        : submissionError(undefined, undefined),
    )
  }
  settings.value = outcome.value.data
  isReplacing.value = false
  await invalidateTeamBillingStatus(queryClient, teamSlug.value)
  toast.add({
    summary: outcome.value.message ?? "Key saved.",
    severity: "success",
    life: 3500,
  })
}

const saveModel = async (model: string | null): Promise<void> => {
  const { signal } = requests
  const outcome = await requestForTeam(
    () => teamSlug.value,
    (team) => updateAiModel(team, model, signal),
  )
  if (outcome.stale || signal.aborted) {
    return
  }
  if ("error" in outcome) {
    const { error } = outcome
    throw new Error(
      isApiError(error)
        ? submissionError(error.response.status, error.data, "The model could not be saved. Try again.")
        : "The model could not be saved. Try again.",
    )
  }
  settings.value = outcome.value.data
  toast.add({
    summary: outcome.value.message ?? "Model saved.",
    severity: "success",
    life: 3500,
  })
}

const remove = async (): Promise<void> => {
  const current = settings.value
  if (!current) {
    return
  }
  const { signal } = requests
  isRemoving.value = true
  const outcome = await requestForTeam(
    () => teamSlug.value,
    (team) => removeAiProviderKey(team, { settings: current, signal }),
  )
  if (outcome.stale || signal.aborted) {
    return
  }
  isRemoving.value = false
  if ("error" in outcome) {
    toast.add({
      summary: outcome.error instanceof VaultError ? outcome.error.message : "Failed to remove the key.",
      severity: "error",
      life: 3500,
    })
    return
  }
  settings.value = outcome.value.data
  isReplacing.value = false
  showRemoveDialog.value = false
  await invalidateTeamBillingStatus(queryClient, teamSlug.value)
  toast.add({
    summary: outcome.value.message ?? "Key removed.",
    severity: "success",
    life: 3500,
  })
}

watch(teamSlug, load, {
  immediate: true,
})
</script>

<style scoped>
.settings,
section,
fieldset {
  display: flex;
  flex-direction: column;
}

.settings {
  gap: 2.5rem;
}

section,
fieldset {
  gap: 1rem;
}

fieldset {
  min-width: 0;
  margin: 0;
  padding: 0;
  border: 0;
}

section {
  border-top: 1px solid var(--p-content-border-color);
  padding-top: 2.5rem;
}

h2,
legend {
  margin: 0;
  padding: 0;
  font-size: 1rem;
  font-weight: 500;
}

legend {
  margin-bottom: 0.5rem;
}

.source {
  display: flex;
  align-items: center;
  gap: 0.625rem;
}

.key-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 1rem;
}

.block {
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
}

.key-row h3 {
  margin: 0 0 0.25rem 0;
  font-size: 1rem;
  font-weight: 500;
}

.masked-key {
  font-family: var(--font-mono);
  color: var(--p-text-muted-color);
}

.facts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
  gap: 0.75rem 2rem;
  margin: 0;
}

.facts dt {
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}

.facts dd {
  margin: 0.125rem 0 0 0;
}

.card-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.empty {
  margin: 0;
  color: var(--p-text-muted-color);
}

.model {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.25rem 0.75rem;
  margin: 0;
}

.model code {
  font-family: var(--font-mono);
}

.protection {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  margin: 0;
  padding: 0;
  list-style: none;
}

.protection li {
  display: flex;
  align-items: baseline;
  gap: 0.75rem;
}

.protection i {
  color: var(--p-text-muted-color);
}

.dialog-description {
  margin: 0;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}
</style>
