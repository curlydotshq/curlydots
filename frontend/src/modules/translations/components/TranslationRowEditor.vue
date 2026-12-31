<template>
  <div class="translation-row" :class="{ 'translation-row-dirty': isDirty }">
    <div class="translation-row-header">
      <div class="translation-language">
        <LanguageTokenLabel
          class="translation-language-name"
          :token="translation.language_code"
          :fallback="translation.language_name"
        />
        <Tag :value="languageTag(translation.language_code)" severity="info" class="language-tag" />
      </div>
      <div class="translation-meta">
        <span v-if="translation.latest_is_ai_translation" class="translation-ai-label">AI</span>
        <span
          v-if="translation.latest_created_at"
          class="translation-version"
          :title="currentVersionTooltip(translation.latest_created_at)"
        >
          Version {{ displayVersion(translation.latest_version) }}
        </span>
      </div>
    </div>

    <Textarea
      :model-value="modelValue"
      autoResize
      rows="2"
      class="translation-input"
      :invalid="Boolean(error)"
      :aria-label="translation.language_name"
      :aria-describedby="openFindingIds || undefined"
      @update:modelValue="(value) => emit('update:modelValue', String(value))"
      @input="emit('clear-error')"
    />
    <small v-if="error" class="error-text">
      {{ error }}
    </small>

    <TranslationQaFindings
      v-if="translation.qa_findings.length"
      :findings="translation.qa_findings"
      :language-name="translation.language_name"
      :is-dirty="isDirty"
      :is-busy="isDismissing"
      @dismiss="(finding, isDismissed) => emit('dismiss-finding', finding, isDismissed)"
    />

    <button v-if="translation.latest_version > 0" type="button" class="history-link" @click="emit('toggle-history')">
      History ({{ translation.value_history.length }})
    </button>

    <div v-if="historyVisible" class="history-table-wrapper">
      <TranslationHistoryTable :entries="translation.value_history" />
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import Tag from 'primevue/tag'
import Textarea from 'primevue/textarea'
import LanguageTokenLabel from '../../../components/LanguageTokenLabel.vue'
import { parseLanguageToken } from '../../projects/languageTokens'
import type { TranslationQaFindingData } from '../../../types/generated'
import TranslationHistoryTable from './TranslationHistoryTable.vue'
import TranslationQaFindings from './TranslationQaFindings.vue'
import type { TranslationLanguage } from '../types'

interface Props {
  translation: TranslationLanguage
  modelValue: string
  error?: string
  isDirty: boolean
  historyVisible: boolean
  isDismissing: boolean
}

interface Emits {
  (event: 'update:modelValue', value: string): void
  (event: 'clear-error' | 'toggle-history'): void
  (event: 'dismiss-finding', finding: TranslationQaFindingData, isDismissed: boolean): void
}

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

const openFindingIds = computed(() => props.translation.qa_findings
  .filter((finding) => !finding.is_dismissed)
  .map((finding) => `finding-${finding.id}`).join(' '))

const formatHistoryDate = (date: string | null): string =>
  date ? new Date(date).toLocaleString() : '—'

const currentVersionTooltip = (date: TranslationLanguage['latest_created_at']): string =>
  `Created ${formatHistoryDate(date)}`

const displayVersion = (version: number): number => version + 1

const languageTag = (token: string): string => parseLanguageToken(token)?.languageTag ?? token
</script>

<style scoped>
.translation-row {
  padding: 0.75rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
}

.translation-row-dirty {
  border-color: var(--p-primary-color);
}

.translation-row-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 0.5rem;
  width: 100%;
}

.translation-language {
  display: flex;
  gap: 0.5rem;
  align-items: center;
  min-width: 0;
}

.translation-meta {
  align-items: center;
  display: flex;
  gap: 0.5rem;
  justify-content: flex-end;
  min-height: 1.75rem;
  text-align: right;
}

.translation-language-name {
  font-weight: 500;
}

.language-tag {
  text-transform: uppercase;
}

.translation-version {
  color: var(--p-text-muted-color);
  cursor: help;
  font-size: 0.8125rem;
}

.translation-ai-label {
  background: var(--p-primary-color);
  border-radius: var(--p-content-border-radius);
  color: var(--p-primary-contrast-color);
  font-size: 0.8125rem;
  font-weight: 600;
  line-height: 1;
  padding: 0.2rem 0.45rem;
}

.translation-input {
  width: 100%;
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}

.history-link {
  background: none;
  border: none;
  color: var(--p-primary-color);
  cursor: pointer;
  font-size: 0.8125rem;
  margin-top: 0.5rem;
  padding: 0;
  text-decoration: underline;
}

.history-link:hover {
  color: var(--p-primary-700);
}

.history-table-wrapper {
  margin-top: 0.5rem;
  overflow-x: auto;
}
</style>
