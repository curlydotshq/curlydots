<template>
  <form class="model-form" @submit.prevent="submit">
    <Message v-if="loadFailed" severity="error" :closable="false">
      The models could not be loaded from {{ props.providerLabel }}.
      <Button type="button" label="Try again" size="small" text @click="loadModels" />
    </Message>
    <Message v-else-if="isMissing" severity="warn" :closable="false">
      {{ props.providerLabel }} no longer lists {{ props.model }} for this key. Choose another model if translations fail.
    </Message>
    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

    <div class="field">
      <label id="ai-model-label">Model for all AI requests</label>
      <Select
        v-model="selected"
        aria-labelledby="ai-model-label"
        :options="options"
        option-label="label"
        option-value="id"
        filter
        :auto-filter-focus="true"
        filter-placeholder="Search models"
        :loading="models === null && !loadFailed"
        :disabled="models === null || isSaving"
      />
      <small>
        {{ hint }}
      </small>
    </div>

    <div class="form-actions">
      <Button
        type="submit"
        label="Save model"
        :loading="isSaving"
        :disabled="models === null || isSaving || selected === saved"
      />
    </div>
  </form>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Message from "primevue/message"
import Select from "primevue/select"
import { computed, onBeforeUnmount, ref, watch } from "vue"

import type { TeamAiModelData, TeamAiModelListData } from "../../../types/generated"
import { awaitModels, DEFAULT_MODEL, modelOptions } from "../logic/aiModels"

const props = defineProps<{
  providerLabel: string
  /** The team's choice, or null while it uses the default. */
  model: string | null
  defaultModel: string
  load: (signal: AbortSignal) => Promise<TeamAiModelListData>
  /** Resolves when the model was saved; rejects with an Error whose message is shown. */
  save: (model: string | null) => Promise<void>
}>()

const models = ref<TeamAiModelData[] | null>(null)
const loadFailed = ref(false)
const isSaving = ref(false)
const error = ref<string | null>(null)
const saved = computed(() => props.model ?? DEFAULT_MODEL)
const selected = ref(saved.value)
const requests = new AbortController()
onBeforeUnmount(() => requests.abort())

const options = computed(() => modelOptions(models.value ?? [], props.model, props.defaultModel))
const isMissing = computed(
  () => models.value !== null && props.model !== null && !models.value.some((model) => model.id === props.model),
)
const hint = computed(() => {
  if (models.value === null && !loadFailed.value) {
    return `Loading the models your key can use from ${props.providerLabel}…`
  }
  return models.value?.find((model) => model.id === selected.value)?.has_price === false
    ? `${props.providerLabel} bills you for this model. CurlyDots has no price for it, so the usage page shows its cost as $0.`
    : `Used for every new AI request of your team. ${props.providerLabel} bills you at this model's price.`
})

const loadModels = async (): Promise<void> => {
  loadFailed.value = false
  try {
    models.value = await awaitModels(() => props.load(requests.signal), requests.signal)
  } catch {
    loadFailed.value = !requests.signal.aborted
  }
}

const submit = async (): Promise<void> => {
  if (isSaving.value) {
    return
  }
  isSaving.value = true
  error.value = null
  try {
    await props.save(selected.value === DEFAULT_MODEL ? null : selected.value)
  } catch (error_) {
    error.value = error_ instanceof Error ? error_.message : "The model could not be saved. Try again."
  } finally {
    isSaving.value = false
  }
}

watch(saved, (model) => {
  selected.value = model
})
void loadModels()
</script>

<style scoped>
.model-form {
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

.field label {
  font-weight: 500;
  font-size: 0.9375rem;
}

.field small {
  color: var(--p-text-muted-color);
}

.form-actions {
  display: flex;
  justify-content: flex-end;
}
</style>
