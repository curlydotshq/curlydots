<template>
  <DataTable :value="sortableRows" :data-key="rowKey" row-hover removable-sort scrollable class="breakdown-table">
    <Column :header="labelHeader" :sort-field="label" sortable class="label-cell">
      <template #body="{ data }">
        <slot name="label" :row="data">{{ label(data) }}</slot>
      </template>
    </Column>
    <Column header="Requests" field="requests" sortable class="num">
      <template #body="{ data }">{{ formatCount(data.requests) }}</template>
    </Column>
    <Column v-if="showFailed" header="Failed" field="failed_requests" sortable class="num">
      <template #body="{ data }">
        <span :class="{ danger: (data.failed_requests ?? 0) > 0 }">
          {{ formatCount(data.failed_requests ?? 0) }}
        </span>
      </template>
    </Column>
    <Column v-if="showOwnKey" header="Own key" field="team_key_requests" sortable class="num">
      <template #body="{ data }">
        <template v-if="(data.team_key_requests ?? 0) > 0">
          {{ formatCount(data.team_key_requests ?? 0) }}
        </template>
        <span v-else class="muted">—</span>
      </template>
    </Column>
    <Column v-if="billingEnabled" header="AI credit used" field="credit_used" sortable class="num">
      <template #body="{ data }">{{ formatUsd(data.credit_used) }}</template>
    </Column>
  </DataTable>
</template>

<script setup lang="ts" generic="Row extends UsageBreakdownRow">
import Column from "primevue/column"
import DataTable from "primevue/datatable"
import { computed } from "vue"

import { formatCount, formatUsd } from "../../aiUsage/logic/report"
import type { UsageBreakdownRow } from "../logic/usage"

const props = defineProps<{
  rows: Row[]
  rowKey: string
  labelHeader: string
  label: (row: Row) => string
  billingEnabled: boolean
  showFailed?: boolean
  showOwnKey?: boolean
}>()

defineSlots<{
  label?: (props: { row: Row }) => unknown
}>()

const sortableRows = computed(() =>
  // oxlint-disable-next-line oxc/no-map-spread -- the rows belong to the query cache, so they must not be changed in place
  props.rows.map((row) => ({ ...row, credit_used: row.charged_usd_micros ?? row.billed_usd_micros })),
)
</script>

<style scoped>
.breakdown-table :deep(td.num),
.breakdown-table :deep(th.num) {
  text-align: right;
  white-space: nowrap;
  font-family: var(--font-mono);
  font-size: 0.875rem;
}
.breakdown-table :deep(th.num .p-datatable-column-header-content) {
  justify-content: flex-end;
}
.breakdown-table :deep(td.label-cell) {
  white-space: nowrap;
  font-weight: 500;
}
.muted {
  color: var(--p-text-muted-color);
}
.danger {
  color: var(--danger);
}
</style>
