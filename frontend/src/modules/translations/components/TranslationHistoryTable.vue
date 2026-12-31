<template>
  <table class="history-table">
    <thead>
      <tr>
        <th>Version</th>
        <th>Value</th>
        <th>Created</th>
        <th>Mode</th>
      </tr>
    </thead>
    <tbody>
      <tr v-for="historyEntry in entries" :key="historyEntry.version">
        <td>{{ displayVersion(historyEntry.version) }}</td>
        <td class="history-value-cell">{{ historyEntry.value }}</td>
        <td>{{ formatHistoryDate(historyEntry.created_at) }}</td>
        <td>{{ historyEntry.is_ai_translation ? 'ai' : 'human' }}</td>
      </tr>
    </tbody>
  </table>
</template>

<script setup lang="ts">
import type { TranslationValueHistory } from '../types'

interface Props {
  entries: TranslationValueHistory[]
}

defineProps<Props>()

const displayVersion = (version: number): number => version + 1

const formatHistoryDate = (date: string | null): string =>
  date ? new Date(date).toLocaleString() : '—'
</script>

<style scoped>
.history-table {
  border-collapse: collapse;
  font-size: 0.8125rem;
  width: 100%;
}

.history-table th,
.history-table td {
  border-bottom: 1px solid var(--p-content-border-color);
  padding: 0.35rem 0.5rem;
  text-align: left;
  vertical-align: top;
}

.history-table th {
  color: var(--p-text-muted-color);
  font-weight: 600;
}

.history-value-cell {
  max-width: 26rem;
  white-space: pre-wrap;
  word-break: break-word;
}
</style>
