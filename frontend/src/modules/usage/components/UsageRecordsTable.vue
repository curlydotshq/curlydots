<template>
  <div class="table-wrap" role="region" aria-labelledby="usage-requests" tabindex="0">
    <table>
      <thead>
        <tr>
          <th scope="col">Time (UTC)</th>
          <th scope="col">Project · translation key</th>
          <th scope="col">API key</th>
          <th scope="col">Status</th>
          <th v-if="billingEnabled" scope="col" class="num">AI credit used</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="record in records" :key="record.id">
          <td class="time">{{ timestamp.format(new Date(record.created_at)) }}</td>
          <td class="project">
            <span>{{ record.project_name ?? "–" }}</span>
            <small>
              {{ record.translation_key ?? featureLabels[record.feature] ?? "Translation" }}
              <template v-if="record.language_code"> → {{ languageLabel(record.language_code) }}</template>
              <template v-if="record.translation_key && record.feature === 'translation_repair'">
                · {{ featureLabels[record.feature] }}</template
              >
            </small>
          </td>
          <td>
            {{ keyLabel(record.credential_source) }}
            <small v-if="record.model">{{ record.model }}</small>
          </td>
          <td :class="{ failed: record.status === 'failed' }">
            {{ record.status === "failed" ? "Failed" : "Succeeded" }}
          </td>
          <td v-if="billingEnabled" class="num">{{ formatUsdMicros(record.charged_usd_micros ?? 0) }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<script setup lang="ts">
import type { TeamAiUsageRecordData } from "../../../types/generated"
import { formatUsdMicros } from "../../billing/logic/money"
import { featureLabels, keyLabel, languageLabel } from "../logic/usage"

defineProps<{
  records: TeamAiUsageRecordData[]
  billingEnabled: boolean
}>()

const timestamp = new Intl.DateTimeFormat("en-US", { dateStyle: "short", timeStyle: "short", timeZone: "UTC" })
</script>

<style scoped>
.table-wrap {
  overflow-x: auto;
}
table {
  width: 100%;
  border-collapse: collapse;
}
th,
td {
  padding: 1rem 1.25rem;
  border-bottom: 1px solid var(--p-content-border-color);
  text-align: left;
  vertical-align: top;
}
th {
  color: var(--p-text-muted-color);
  font-family: var(--font-mono);
  font-size: 0.875rem;
  font-weight: 400;
  white-space: nowrap;
}
td:not(.project) {
  font-family: var(--font-mono);
  font-size: 0.875rem;
  line-height: 1.6;
  white-space: nowrap;
}
th:first-child,
td:first-child {
  padding-left: var(--page-gutter);
}
th:last-child,
td:last-child {
  padding-right: var(--page-gutter);
}
td span {
  display: block;
}
small {
  display: block;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
  overflow-wrap: anywhere;
}
.num {
  text-align: right;
}
.time {
  color: var(--p-text-muted-color);
}
.project {
  min-width: 11rem;
  overflow-wrap: anywhere;
}
.failed {
  color: var(--danger);
}
</style>
