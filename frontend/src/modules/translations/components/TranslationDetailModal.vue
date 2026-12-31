<template>
  <Dialog
    v-model:visible="localVisible"
    :aria-label="title"
    modal
    :dismissable-mask="!hasChanges && !isBusy"
    :closable="!isBusy"
    :close-on-escape="!isBusy"
    :style="{ width: '800px', maxWidth: '95vw' }"
  >
    <template #header>
      <div class="detail-header">
        <strong>{{ title }}</strong>
        <div class="detail-nav">
          <Button label="Previous" icon="pi pi-chevron-left" size="small" text severity="secondary"
            :disabled="!canPrevious || isBusy" @click="emit('navigate', -1)" />
          <Button label="Next" icon="pi pi-chevron-right" icon-pos="right" size="small" text severity="secondary"
            :disabled="!canNext || isBusy" @click="emit('navigate', 1)" />
        </div>
      </div>
    </template>
    <div class="detail-content">
      <div v-if="isDetailPending" class="loading-state">
        <ProgressSpinner />
      </div>

      <div v-else-if="isDetailError" class="error-state">
        <Message severity="error" :closable="false" class="error-message">
          {{ detailErrorMessage }}
        </Message>
        <Button label="Retry" severity="secondary" @click="emit('retry')" />
      </div>

      <div v-else-if="detailData" class="detail-body">
        <TranslationKeySection :translation-key="detailData.key" />

        <TranslationContextSection
          :has-context="detailData.has_context"
          :context="detailData.context"
          :show-context-toggle="showContextToggle"
          :is-context-expanded="isContextExpanded"
          @toggle-expand="emit('toggle-context')"
        />

        <section class="detail-section">
          <h4>Translations</h4>

          <div v-if="languagesWithFindings.length" class="finding-jumps">
            <Button
              v-for="item in languagesWithFindings"
              :key="item.code"
              :icon="item.severity === 'error' ? 'pi pi-times-circle' : 'pi pi-exclamation-triangle'"
              :label="`${item.name}: ${item.label}`"
              :severity="item.severity === 'error' ? 'danger' : 'warn'"
              size="small"
              outlined
              @click="showLanguage(item.code)"
            />
          </div>

          <Message v-if="saveSuccess" severity="success" :closable="false" class="success-message">
            {{ saveSuccess }}
          </Message>

          <Message v-if="saveError" severity="error" :closable="false" class="error-message">
            {{ saveError }}
          </Message>

          <div v-if="detailData.translations.length > 0" class="translations-grid">
            <TranslationRowEditor
              v-for="translation in detailData.translations"
              :key="translation.language_code"
              :ref="(row) => setRow(translation.language_code, row)"
              :translation="translation"
              :model-value="draftValue(translation.language_code)"
              :error="fieldErrors[translation.language_code]"
              :is-dirty="isDirty(translation.language_code)"
              :history-visible="isHistoryVisible(translation.language_code)"
              @update:modelValue="
                (value) =>
                  emit('update-translation-value', {
                    languageCode: translation.language_code,
                    value,
                  })
              "
              :is-dismissing="isDismissing"
              @dismiss-finding="(finding, isDismissed) => emit('dismiss-finding', finding, isDismissed)"
              @clear-error="emit('clear-field-error', translation.language_code)"
              @toggle-history="emit('toggle-history', translation.language_code)"
            />
          </div>
          <p v-else class="no-data">No translations yet</p>
        </section>
      </div>
    </div>

    <template #footer>
      <div class="dialog-footer">
        <Button
          v-if="detailData"
          label="Delete key"
          icon="pi pi-trash"
          severity="danger"
          text
          class="delete-key-button"
          :disabled="isBusy || isDetailPending"
          @click="emit('request-delete')"
        />
        <div class="dialog-footer-actions">
          <Button label="Close" :disabled="isBusy" severity="secondary" text @click="emit('close')" />
          <Button
            label="Save"
            :loading="isSaving"
            :disabled="!hasChanges || isBusy || isDetailPending"
            @click="emit('save')"
          />
        </div>
      </div>
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue'
import type { ComponentPublicInstance } from 'vue'
import Dialog from 'primevue/dialog'
import Button from 'primevue/button'
import Message from 'primevue/message'
import ProgressSpinner from 'primevue/progressspinner'
import TranslationKeySection from './TranslationKeySection.vue'
import TranslationContextSection from './TranslationContextSection.vue'
import TranslationRowEditor from './TranslationRowEditor.vue'
import { qaCountLabel } from '../logic/qa'
import type { TranslationQaFindingData } from '../../../types/generated'
import type { TranslationKeyDetail } from '../types'

interface Props {
  visible: boolean
  title: string
  canPrevious: boolean
  canNext: boolean
  isDetailPending: boolean
  isDetailError: boolean
  detailErrorMessage: string
  detailData: TranslationKeyDetail | null
  saveSuccess: string | null
  saveError: string | null
  isSaving: boolean
  isDeleting: boolean
  isDismissing: boolean
  hasChanges: boolean
  isContextExpanded: boolean
  showContextToggle: boolean
  draftTranslations: Record<string, string>
  originalTranslations: Record<string, string>
  fieldErrors: Record<string, string>
  visibleHistories: Record<string, boolean>
}

interface TranslationValuePayload {
  languageCode: string
  value: string
}

interface Emits {
  (event: 'navigate', direction: -1 | 1): void
  (event: 'close' | 'save' | 'retry' | 'toggle-context' | 'request-delete'): void
  (event: 'update-translation-value', payload: TranslationValuePayload): void
  (event: 'dismiss-finding', finding: TranslationQaFindingData, isDismissed: boolean): void
  (event: 'clear-field-error' | 'toggle-history', languageCode: string): void
}

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

const isBusy = computed(() => props.isSaving || props.isDeleting)

const localVisible = computed({
  get: (): boolean => props.visible,
  set: (value: boolean): void => {
    if (!value) {
      emit('close')
    }
  },
})

const languagesWithFindings = computed(() => (props.detailData?.translations ?? []).flatMap((translation) => {
  const open = translation.qa_findings.filter((finding) => !finding.is_dismissed)
  const errors = open.filter((finding) => finding.severity === 'error').length
  const warnings = open.length - errors
  const counts = [
    ...errors ? [qaCountLabel(errors, 'error')] : [],
    ...warnings ? [qaCountLabel(warnings, 'warning')] : [],
  ]
  return counts.length
    ? [{ code: translation.language_code, name: translation.language_name, severity: errors ? 'error' : 'warning', label: counts.join(', ') }]
    : []
}))

const rowElements = new Map<string, HTMLElement>()
const setRow = (languageCode: string, row: Element | ComponentPublicInstance | null): void => {
  if (row && '$el' in row) {
    rowElements.set(languageCode, row.$el as HTMLElement)
  } else {
    rowElements.delete(languageCode)
  }
}
const showLanguage = (languageCode: string): void => {
  const row = rowElements.get(languageCode)
  row?.querySelector('textarea')?.focus({ preventScroll: true })
  row?.scrollIntoView({ block: 'nearest' })
}

const draftValue = (languageCode: string): string => props.draftTranslations[languageCode] ?? ''

const isHistoryVisible = (languageCode: string): boolean =>
  props.visibleHistories[languageCode] === true

const isDirty = (languageCode: string): boolean =>
  (props.originalTranslations[languageCode] ?? '') !== draftValue(languageCode)

const onBeforeUnload = (event: BeforeUnloadEvent): void => {
  if (!props.visible || !props.hasChanges) {
    return
  }
  event.preventDefault()
}

onMounted(() => globalThis.addEventListener('beforeunload', onBeforeUnload))
onBeforeUnmount(() => globalThis.removeEventListener('beforeunload', onBeforeUnload))
</script>

<style scoped>
.detail-header {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  flex: 1;
  gap: 0.25rem;
}

.detail-header strong {
  flex: 1 1 10rem;
  min-width: 0;
  overflow-wrap: anywhere;
}

.detail-nav {
  display: inline-flex;
  align-items: center;
  flex-wrap: nowrap;
  flex-shrink: 0;
  gap: 0.25rem;
}

.detail-content {
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
}

.loading-state {
  display: flex;
  justify-content: center;
  padding: 4rem 0;
}

.error-state {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  align-items: center;
  justify-content: center;
  padding: 4rem 2rem;
  text-align: center;
  border: 1px dashed var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
}

.error-state .error-message {
  width: 100%;
}

.detail-body {
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
  max-height: 70vh;
  overflow-y: auto;
  padding-right: 0.25rem;
}

.detail-section {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.detail-section h4 {
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  font-weight: 400;
  text-transform: uppercase;
  color: var(--p-text-muted-color);
  margin: 0;
}

.finding-jumps {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin: 0.25rem 0;
}

.translations-grid {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.dialog-footer {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 0.5rem;
  width: 100%;
}

.delete-key-button {
  margin-right: auto;
}

.dialog-footer-actions {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.no-data {
  color: var(--p-text-muted-color);
  font-style: italic;
  margin: 0;
}
</style>
