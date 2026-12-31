<template>
  <div class="container">
    <DataTable
      :value="entries"
      :loading="loading"
      :data-key="entryKey"
      row-hover
      class="glossary-table"
      @row-click="(event: { data: GlossaryEntryData }) => emit('edit', event.data)"
    >
      <Column :header="sharedLanguage('source_language') ?? 'Source language'" body-class="col-source">
        <template #body="{ data }">
          <LanguageTokenLabel
            class="language"
            :class="{ 'in-header': sharedLanguage('source_language') }"
            :token="data.source_language"
          />
          <button type="button" class="term" dir="auto" @click.stop="emit('edit', data)">{{ data.term }}</button>
        </template>
      </Column>
      <Column :header="sharedLanguage('target_language') ?? 'Target language'" body-class="col-target">
        <template #body="{ data }">
          <LanguageTokenLabel
            class="language"
            :class="{ 'in-header': sharedLanguage('target_language') }"
            :token="data.target_language"
          />
          <ul>
            <li v-for="sense in data.senses" :key="sense.translation">
              <span dir="auto">{{ sense.translation }}</span>
              <small v-if="sense.meaning" dir="auto">{{ sense.meaning }}</small>
            </li>
          </ul>
        </template>
      </Column>
      <Column header="Origin" body-class="col-origin">
        <template #body="{ data }">
          <Tag v-if="data.origin === 'user'" value="Manual" severity="secondary" />
          <span v-else class="muted">CurlyDots</span>
        </template>
      </Column>
      <Column body-class="col-actions">
        <template #header><span class="sr-only">Actions</span></template>
        <template #body="{ data }">
          <Button
            icon="pi pi-pencil"
            :aria-label="`Edit ${data.term}`"
            title="Edit"
            severity="secondary"
            text
            rounded
            size="small"
            @click.stop="emit('edit', data)"
          />
          <Button
            icon="pi pi-trash"
            :aria-label="`Delete ${data.term}`"
            title="Delete"
            severity="danger"
            text
            rounded
            size="small"
            @click.stop="emit('delete', data)"
          />
        </template>
      </Column>
    </DataTable>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Column from "primevue/column"
import DataTable from "primevue/datatable"
import Tag from "primevue/tag"

import LanguageTokenLabel from "../../../components/LanguageTokenLabel.vue"
import type { GlossaryEntryData } from "../../../types/generated"
import { languageDisplayName } from "../../projects/languageTokens"

const props = defineProps<{
  entries: GlossaryEntryData[]
  loading: boolean
}>()
const emit = defineEmits<{
  edit: [entry: GlossaryEntryData]
  delete: [entry: GlossaryEntryData]
}>()

/** The column header names the language when every listed entry has the same one. */
const sharedLanguage = (field: "source_language" | "target_language"): string | null => {
  const [first, ...others] = props.entries
  return first && others.every((entry) => entry[field] === first[field]) ? languageDisplayName(first[field]) : null
}
const entryKey = (entry: GlossaryEntryData): string =>
  [entry.source_language, entry.target_language, entry.term].join("|")
</script>

<style scoped>
.container {
  container-type: inline-size;
}

.glossary-table :deep(tbody tr) {
  cursor: pointer;
}
.glossary-table :deep(td) {
  vertical-align: top;
}
.glossary-table :deep(.col-source),
.glossary-table :deep(.col-target) {
  width: 50%;
  overflow-wrap: anywhere;
}
.glossary-table :deep(.col-origin),
.glossary-table :deep(.col-actions) {
  width: 1%;
  white-space: nowrap;
}
.term {
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font-size: inherit;
  font-weight: 500;
  text-align: left;
  overflow-wrap: anywhere;
  cursor: pointer;
}
ul {
  display: grid;
  gap: 0.5rem;
  margin: 0;
  padding: 0;
  list-style: none;
  overflow-wrap: anywhere;
}
li {
  display: grid;
}
.language {
  display: block;
}
.language.in-header {
  display: none;
}
.language,
.muted,
small {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  margin: -1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
@container (max-width: 800px) {
  .glossary-table :deep(thead) {
    display: none;
  }
  .glossary-table :deep(tbody tr) {
    display: grid;
    grid-template:
      "source target" auto
      "origin actions" auto / minmax(0, 1fr) minmax(0, 1fr);
    gap: 0.75rem 1.5rem;
    padding: 1rem var(--page-gutter);
    border-bottom: 1px solid var(--p-content-border-color);
  }
  .glossary-table :deep(tbody tr:last-child) {
    border-bottom: 0;
  }
  .glossary-table :deep(tbody tr td) {
    padding: 0;
    border: 0;
  }
  .glossary-table :deep(.col-source) {
    grid-area: source;
    width: auto;
  }
  .glossary-table :deep(.col-target) {
    grid-area: target;
    width: auto;
  }
  .glossary-table :deep(.col-origin) {
    grid-area: origin;
    width: auto;
    align-self: center;
  }
  .glossary-table :deep(.col-actions) {
    grid-area: actions;
    width: auto;
    text-align: end;
  }
  .language.in-header {
    display: block;
  }
}
</style>
