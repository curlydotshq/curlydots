<template>
  <Dialog
    v-model:visible="localVisible"
    modal
    header="Translate with AI"
    :closable="!pending"
    :dismissable-mask="!pending"
    :close-on-escape="!pending"
    :style="{ width: '32rem', maxWidth: '95vw' }"
  >
    <div class="dialog-body">
      <p class="intro">
        Queue batch translations for <strong>{{ selectedCount }}</strong>
        {{ selectedCount === 1 ? "selected key" : "selected keys" }}.
      </p>

      <Message v-if="pausedMessage" severity="warn" :closable="false">
        {{ pausedMessage }}
      </Message>

      <Message v-if="error" severity="error" :closable="false">
        {{ error }}
      </Message>

      <fieldset class="field-group" :disabled="pending">
        <legend>What to translate</legend>
        <label class="radio-option">
          <RadioButton v-model="mode" input-id="translate-mode-missing" name="translate-mode" value="missing_only" />
          <span class="option-text">
            <strong>Missing translations only</strong>
            <span class="muted">Translate target languages that don't have a value yet.</span>
          </span>
        </label>
        <label class="radio-option">
          <RadioButton v-model="mode" input-id="translate-mode-overwrite-ai" name="translate-mode" value="overwrite_ai" />
          <span class="option-text">
            <strong>Missing and existing AI translations</strong>
            <span class="muted">Also retranslate existing AI translations. Human-edited translations stay untouched.</span>
          </span>
        </label>
      </fieldset>

      <fieldset class="field-group" :disabled="pending">
        <legend>Target languages</legend>
        <label class="radio-option">
          <RadioButton v-model="languageScope" input-id="translate-langs-all" name="translate-langs" value="all" />
          <span class="option-text">
            <strong>All target languages ({{ targetLanguages.length }})</strong>
          </span>
        </label>
        <label class="radio-option">
          <RadioButton v-model="languageScope" input-id="translate-langs-selected" name="translate-langs" value="selected" />
          <span class="option-text">
            <strong>Selected languages</strong>
          </span>
        </label>

        <div v-if="languageScope === 'selected'" class="language-grid">
          <label v-for="language in targetLanguages" :key="language" class="language-checkbox">
            <Checkbox v-model="selectedLanguages" :value="language" :input-id="`translate-lang-${language}`" />
            <LanguageTokenLabel :token="language" />
          </label>
        </div>
      </fieldset>
    </div>

    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" text :disabled="pending" @click="emit('close')" />
      <Button
        type="button"
        label="Translate"
        icon="pi pi-sparkles"
        :loading="pending"
        :disabled="!canSubmit || pending"
        @click="handleSubmit"
      />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Checkbox from "primevue/checkbox"
import Dialog from "primevue/dialog"
import Message from "primevue/message"
import RadioButton from "primevue/radiobutton"
import { computed, ref, watch } from "vue"

import LanguageTokenLabel from "../../../components/LanguageTokenLabel.vue"
import { canSubmitTranslate, pausedReasonMessage, resolveTargetLanguages } from "../logic/actions"
import type { TranslateKeysMode } from "../types"

interface Props {
  visible: boolean
  selectedCount: number
  targetLanguages: string[]
  aiPausedReason: string | null
  pending: boolean
  error: string | null
}

interface SubmitPayload {
  mode: TranslateKeysMode
  languages: string[] | undefined
}

const props = defineProps<Props>()
const emit = defineEmits<{
  close: []
  submit: [payload: SubmitPayload]
}>()

const mode = ref<TranslateKeysMode>("missing_only")
const languageScope = ref<"all" | "selected">("all")
const selectedLanguages = ref<string[]>([])

watch(
  () => props.visible,
  (visible) => {
    if (visible) {
      mode.value = "missing_only"
      languageScope.value = "all"
      selectedLanguages.value = [...props.targetLanguages]
    }
  },
)

const localVisible = computed({
  get: (): boolean => props.visible,
  set: (value: boolean): void => {
    if (!value && !props.pending) {
      emit("close")
    }
  },
})

const pausedMessage = computed(() => pausedReasonMessage(props.aiPausedReason))

const canSubmit = computed(() =>
  canSubmitTranslate({
    keyCount: props.selectedCount,
    targetLanguages: props.targetLanguages,
    allLanguages: languageScope.value === "all",
    selectedLanguages: selectedLanguages.value,
    aiPausedReason: props.aiPausedReason,
  }),
)

const handleSubmit = (): void => {
  if (!canSubmit.value || props.pending) {
    return
  }

  emit("submit", {
    mode: mode.value,
    languages: resolveTargetLanguages(props.targetLanguages, languageScope.value === "all", selectedLanguages.value),
  })
}
</script>

<style scoped>
.dialog-body {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.intro {
  margin: 0;
  line-height: 1.5;
}

.field-group {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
  border: 0;
  margin: 0;
  padding: 0;
}

.field-group legend {
  font-family: var(--font-mono);
  font-size: 0.75rem;
  text-transform: uppercase;
  color: var(--p-text-muted-color);
  margin-bottom: 0.375rem;
  padding: 0;
}

.radio-option {
  display: flex;
  align-items: flex-start;
  gap: 0.625rem;
  cursor: pointer;
}

.option-text {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  line-height: 1.35;
}

.muted {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}

.language-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 0.625rem 1rem;
  padding: 0.5rem 0 0 1.75rem;
}

.language-checkbox {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  cursor: pointer;
}
</style>
