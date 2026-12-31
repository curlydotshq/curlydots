<template>
  <div>
    <div class="toolbar">
      <div class="search-container">
        <IconField>
          <InputIcon class="pi pi-search" />
          <InputText
            v-model="searchQueryModel"
            placeholder="Search keys or values…"
            aria-label="Search keys or values"
            class="search-input"
            @input="emit('search-input')"
          />
          <Button
            v-if="searchQuery"
            class="clear-search"
            icon="pi pi-times"
            aria-label="Clear search"
            severity="secondary"
            text
            rounded
            size="small"
            @click="handleClearSearchClick"
          />
        </IconField>
      </div>
      <Button
        label="Missing only"
        icon="pi pi-filter"
        severity="secondary"
        :outlined="!missingOnly"
        :aria-pressed="missingOnly"
        @click="emit('toggle-missing')"
      />
      <Button
        v-for="option in qaOptions"
        :key="option.severity"
        :label="option.label"
        :icon="qaIcon(option.severity)"
        :severity="option.severity === 'error' ? 'danger' : 'warn'"
        :outlined="qaFilter !== option.severity"
        :aria-pressed="qaFilter === option.severity"
        :aria-label="`Only translations with ${option.severity}s: ${option.label}`"
        @click="emit('toggle-qa', option.severity)"
      />
      <Button
        v-if="qaFilter && totalRecords > 0"
        label="Retranslate all"
        icon="pi pi-refresh"
        severity="primary"
        :loading="isRetranslating"
        :disabled="isRetranslating"
        @click="emit('retranslate-qa')"
      />
    </div>
    <div v-if="retranslateNotice" class="retranslate-notice" role="status">
      <i class="pi pi-check-circle" aria-hidden="true" />
      <span>{{ retranslateNotice }}</span>
    </div>
    <div v-if="retranslateError" class="retranslate-error" role="alert">
      <i class="pi pi-exclamation-triangle" aria-hidden="true" />
      <span>{{ retranslateError }}</span>
    </div>

    <div v-if="selectedKeys.length > 0" class="selection-bar" role="region" aria-label="Selected keys actions">
      <span class="selection-count">
        {{ selectedKeys.length }} {{ selectedKeys.length === 1 ? "key" : "keys" }} selected
      </span>
      <Button
        label="Translate with AI"
        icon="pi pi-sparkles"
        size="small"
        :loading="isTranslating"
        :disabled="!targetLanguages.length || Boolean(aiPausedReason) || isTranslating"
        @click="emit('open-translate')"
      />
      <Button
        label="Clear"
        severity="secondary"
        text
        size="small"
        :disabled="isTranslating"
        @click="emit('clear-selection')"
      />
      <span v-if="pausedMessage" class="selection-paused">{{ pausedMessage }}</span>
      <span v-else-if="!targetLanguages.length" class="selection-paused"
        >Configure target languages in Project Settings first.</span
      >
    </div>

    <div v-if="translateNotice" class="translate-notice" role="status">
      <i class="pi pi-check-circle" aria-hidden="true" />
      <span>{{ translateNotice }}</span>
      <Button
        icon="pi pi-times"
        aria-label="Dismiss notice"
        severity="secondary"
        text
        rounded
        size="small"
        class="dismiss-banner"
        @click="emit('dismiss-notice')"
      />
    </div>

    <FirstUploadSteps v-if="project && isProjectEmpty" :project="project" :error="error" @refresh="emit('retry')" />

    <div v-else-if="isLoading && keys.length === 0" class="page-state">
      <ProgressSpinner />
    </div>

    <div v-else-if="error" class="page-state" role="alert">
      <i class="pi pi-exclamation-triangle" />
      <p>{{ error }}</p>
      <Button label="Retry" severity="secondary" @click="emit('retry')" />
    </div>

    <EmptyState
      v-else-if="!keys.length && searchQuery"
      illustration="search"
      title="No matching keys"
      :description="`No translation keys match “${searchQuery}”.`"
    >
      <Button label="Clear search" severity="secondary" @click="handleClearSearchClick" />
    </EmptyState>
    <EmptyState
      v-else-if="qaFilter && !keys.length"
      illustration="search"
      :title="`No ${missingOnly ? 'matching ' : ''}translations with ${qaFilter}s`"
      description="Resolved and dismissed findings disappear from this list."
    >
      <Button label="Show all keys" severity="secondary" @click="emit('show-all')" />
    </EmptyState>
    <EmptyState
      v-else-if="missingOnly && !keys.length"
      illustration="search"
      title="No missing translations"
      description="No keys are missing target languages."
    >
      <Button label="Show all keys" severity="secondary" @click="emit('toggle-missing')" />
    </EmptyState>

    <div v-else>
      <DataTable
        v-model:selection="selectionModel"
        :value="rows"
        data-key="id"
        :loading="isLoading"
        lazy
        row-hover
        class="translations-table"
        sort-mode="single"
        :sort-field="'key'"
        :sort-order="sortOrder === 'key_asc' ? 1 : -1"
        @sort="(event) => emit('sort-change', event)"
        @row-click="handleRowClick"
      >
        <Column selection-mode="multiple" header-class="col-select" body-class="col-select" />
        <Column field="key" header="Key" sortable header-class="col-key" body-class="col-key">
          <template #body="{ data }">
            <button type="button" class="key-cell" @click.stop="emit('open-key', data)">
              <span v-if="data.default_translation" class="default-translation" dir="auto">{{
                data.default_translation
              }}</span>
              <span class="key-code">{{ data.key }}</span>
            </button>
          </template>
        </Column>
        <Column header="Coverage" header-class="col-coverage" body-class="col-coverage">
          <template #body="{ data }">
            <div v-if="targetLanguages.length" class="coverage">
              <span class="ratio">{{ targetLanguages.length - data.missing.length }}/{{ targetLanguages.length }}</span>
              <span v-if="data.missing.length" class="sr-only">Missing:</span>
              <Tag v-for="language in data.missing" :key="language" severity="warn">
                <LanguageTokenLabel :token="language" />
              </Tag>
              <span v-if="!data.missing.length" class="muted">Complete</span>
            </div>
            <span v-else class="muted">No targets configured</span>
          </template>
        </Column>
        <Column v-if="hasFindings" header="Checks" header-class="col-checks" body-class="col-checks">
          <template #body="{ data }">
            <div v-if="data.checks.length" class="coverage">
              <Tag
                v-for="check in data.checks"
                :key="`${check.language}-${check.severity}`"
                :severity="check.severity === 'error' ? 'danger' : 'warn'"
              >
                <i :class="qaIcon(check.severity)" aria-hidden="true" />
                <LanguageTokenLabel :token="check.language" />
                <span>{{ check.label }}</span>
              </Tag>
            </div>
            <span v-else class="muted">–</span>
          </template>
        </Column>
        <Column field="has_context" header="Context" header-class="col-context" body-class="col-context">
          <template #body="{ data }">
            <i
              role="img"
              :title="data.has_context ? 'Context available' : 'No context'"
              :aria-label="data.has_context ? 'Context available' : 'No context'"
              :class="data.has_context ? 'pi pi-check' : 'pi pi-minus'"
              :style="{ color: data.has_context ? undefined : 'var(--p-surface-500)' }"
            />
          </template>
        </Column>
      </DataTable>

      <Paginator
        v-if="totalRecords > rowsPerPage"
        :rows="rowsPerPage"
        :total-records="totalRecords"
        :first="(currentPage - 1) * rowsPerPage"
        @page="(event) => emit('page-change', event)"
      />
    </div>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Column from "primevue/column"
import DataTable from "primevue/datatable"
import IconField from "primevue/iconfield"
import InputIcon from "primevue/inputicon"
import InputText from "primevue/inputtext"
import Paginator from "primevue/paginator"
import ProgressSpinner from "primevue/progressspinner"
import Tag from "primevue/tag"
import { computed } from "vue"

import EmptyState from "../../../components/EmptyState.vue"
import LanguageTokenLabel from "../../../components/LanguageTokenLabel.vue"
import type { TranslationQaCountsData } from "../../../types/generated"
import { isInteractiveRowClickTarget, pausedReasonMessage } from "../logic/actions"
import { qaCountLabel } from "../logic/qa"
import type { QaSeverity } from "../logic/qa"
import type { Project, TranslationKey } from "../types"
import FirstUploadSteps from "./FirstUploadSteps.vue"

interface Props {
  keys: TranslationKey[]
  selectedKeys: TranslationKey[]
  project: Project | null
  isProjectEmpty: boolean
  targetLanguages: string[]
  aiPausedReason: string | null
  isTranslating: boolean
  translateNotice: string | null
  missingOnly: boolean
  qaFilter: QaSeverity | undefined
  qa: TranslationQaCountsData | null
  isRetranslating?: boolean
  retranslateNotice?: string | null
  retranslateError?: string | null
  isLoading: boolean
  error: string | null
  searchQuery: string
  sortOrder: "key_asc" | "key_desc"
  currentPage: number
  totalRecords: number
  rowsPerPage: number
}

interface SortEvent {
  sortField?: string | ((item: unknown) => string)
  sortOrder?: 1 | -1 | 0 | null
}

interface PageEvent {
  page: number
}

interface RowClickEvent {
  originalEvent?: Event
  data: TranslationKey
}

interface Emits {
  (event: "update:searchQuery", value: string): void
  (event: "update:selectedKeys", value: TranslationKey[]): void
  (
    event:
      | "search-input"
      | "toggle-missing"
      | "show-all"
      | "retry"
      | "clear-search"
      | "retranslate-qa"
      | "open-translate"
      | "clear-selection"
      | "dismiss-notice",
  ): void
  (event: "toggle-qa", value: QaSeverity): void
  (event: "sort-change", value: SortEvent): void
  (event: "open-key", value: TranslationKey): void
  (event: "page-change", value: PageEvent): void
}

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

const pausedMessage = computed(() => pausedReasonMessage(props.aiPausedReason))

const qaIcon = (severity: QaSeverity): string =>
  severity === "error" ? "pi pi-times-circle" : "pi pi-exclamation-triangle"

const severityCounts = (counts: TranslationQaCountsData): [QaSeverity, number][] => [
  ["error", counts.errors],
  ["warning", counts.warnings],
]

// A filter stays visible while it is active, even when its last finding was just resolved.
const qaOptions = computed(() =>
  (props.qa ? severityCounts(props.qa) : [])
    .filter(([severity, count]) => count > 0 || props.qaFilter === severity)
    .map(([severity, count]) => ({ severity, label: qaCountLabel(count, severity) })),
)

const hasFindings = computed(() => props.keys.some((key) => key.qa.length > 0))

const rows = computed(() =>
  props.keys.map((key) => ({
    ...key,
    checks: key.qa.flatMap((counts) =>
      severityCounts(counts)
        .filter(([, count]) => count > 0)
        .map(([severity, count]) => ({
          language: counts.language ?? "",
          severity,
          label: qaCountLabel(count, severity),
        })),
    ),
    missing: props.targetLanguages.filter((target) => !key.languages.includes(target)),
  })),
)

const searchQueryModel = computed({
  get: (): string => props.searchQuery,
  set: (value: string): void => emit("update:searchQuery", value),
})

const selectionModel = computed({
  get: (): TranslationKey[] => props.selectedKeys,
  set: (value: TranslationKey[]): void => emit("update:selectedKeys", value),
})

const handleRowClick = (event: RowClickEvent): void => {
  if (isInteractiveRowClickTarget(event.originalEvent?.target ?? null)) {
    return
  }

  emit("open-key", event.data)
}

const handleClearSearchClick = (): void => {
  emit("update:searchQuery", "")
  emit("clear-search")
}
</script>

<style scoped>
.toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.75rem;
  min-height: var(--bar-height);
  box-sizing: border-box;
  padding: 0.625rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
}

.retranslate-notice,
.retranslate-error {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.625rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
  font-size: 0.875rem;
}

.retranslate-notice {
  color: var(--p-green-700);
}

.retranslate-error {
  color: var(--p-red-600);
}

.selection-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.625rem;
  padding: 0.5rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
  background: color-mix(in srgb, var(--p-primary-color) 8%, transparent);
}

.selection-count {
  font-size: 0.875rem;
  font-weight: 500;
}

.selection-paused {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}

.translate-notice {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.5rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
  font-size: 0.875rem;
  background: color-mix(in srgb, var(--p-green-500) 10%, transparent);
}

.dismiss-banner {
  margin-left: auto;
}

.search-container {
  flex: 1 1 14rem;
  max-width: 28rem;
}

.search-input {
  width: 100%;
  padding-right: 2.5rem;
}

.clear-search {
  position: absolute;
  right: 0.25rem;
  top: 50%;
  transform: translateY(-50%);
}

.coverage {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.ratio {
  min-width: 2.5rem;
  font-family: var(--font-mono);
  font-size: 0.875rem;
}

.muted {
  color: var(--p-text-muted-color);
}

.translations-table :deep(tr) {
  cursor: pointer;
}

.translations-table :deep(.col-select) {
  width: 3rem;
}

.translations-table :deep(.col-key) {
  min-width: 18rem;
}

.translations-table :deep(.col-coverage) {
  min-width: 13.5rem;
}

.translations-table :deep(.col-checks) {
  min-width: 12rem;
}

.translations-table :deep(.col-context) {
  width: 6.25rem;
}

/* One block per key instead of columns. The header keeps select all and sorting. */
@media (max-width: 767px) {
  .translations-table :deep(tr) {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    gap: 0.625rem 1rem;
    padding: 1rem var(--page-gutter);
    border-bottom: 1px solid var(--p-content-border-color);
  }

  .translations-table :deep(tr > :is(.col-select, .col-key, .col-coverage, .col-checks, .col-context)) {
    grid-column: 2;
    width: auto;
    min-width: 0;
    padding: 0;
    border: 0;
  }

  .translations-table :deep(tr > .col-select) {
    grid-column: 1;
  }

  .translations-table :deep(tr > :is(th.col-coverage, th.col-checks, th.col-context)) {
    position: absolute;
    clip-path: inset(50%);
  }

  .translations-table :deep(:is(td.col-checks:not(:has(.coverage)), td.col-context:has(.pi-minus))) {
    display: none;
  }

  .translations-table :deep(td.col-context) {
    color: var(--p-text-muted-color);
    font-size: 0.875rem;
  }

  .translations-table :deep(td.col-context)::after {
    content: " Context";
  }

  .key-cell {
    width: 100%;
  }

  /* A near miss would open the key instead of selecting it */
  .translations-table :deep(.p-checkbox-input) {
    inset: -0.75rem;
    width: auto;
    height: auto;
  }
}

.key-cell {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  text-align: left;
  cursor: pointer;
}

.default-translation {
  color: var(--p-surface-0);
  font-family: var(--font-sans);
  font-size: 0.9375rem;
  font-weight: 500;
  overflow-wrap: anywhere;
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
  overflow: hidden;
}

.key-code {
  color: inherit;
  font-family: var(--font-mono);
  font-size: 0.9375rem;
  overflow-wrap: anywhere;
}

.default-translation + .key-code {
  color: var(--p-surface-300);
  font-size: 0.8125rem;
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
