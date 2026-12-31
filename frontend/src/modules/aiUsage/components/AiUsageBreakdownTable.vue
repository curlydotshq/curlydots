<template>
    <DataTable
        v-model:expanded-rows="expandedRows"
        :value="sortableRows"
        :data-key="rowKey"
        row-hover
        removable-sort
        scrollable
        class="breakdown-table"
        :class="{ nested }"
    >
        <Column v-if="$slots.expansion" expander style="width: 2.5rem" />
        <Column :header="labelHeader" :sort-field="label" sortable class="label-cell">
            <template #body="{ data }">
                <slot name="label" :row="data">{{ label(data) }}</slot>
            </template>
        </Column>
        <Column header="Requests" field="requests" sortable class="num">
            <template #body="{ data }">{{ formatCount(data.requests) }}</template>
        </Column>
        <Column header="Tokens in / out" sort-field="total_tokens" sortable class="num">
            <template #body="{ data }"
                >{{ formatTokens(data.input_tokens) }} / {{ formatTokens(data.output_tokens) }}</template
            >
        </Column>
        <Column header="Provider cost" field="provider_cost_usd_micros" sortable class="num">
            <template #body="{ data }">{{ formatUsd(data.provider_cost_usd_micros) }}</template>
        </Column>
        <Column v-if="billingEnabled" header="Billed" field="billed_usd_micros" sortable class="num">
            <template #body="{ data }">{{ formatUsd(data.billed_usd_micros) }}</template>
        </Column>
        <Column v-if="billingEnabled" header="Margin" field="margin_usd_micros" sortable class="num">
            <template #body="{ data }">
                <span :class="{ danger: data.margin_usd_micros < 0 }">{{ formatUsd(data.margin_usd_micros) }}</span>
                <span class="muted">{{ formatShare(marginRate(data)) }}</span>
            </template>
        </Column>
        <Column header="Batch share" sort-field="batch_share" sortable class="num">
            <template #body="{ data }">{{ formatShare(batchShare(data)) }}</template>
        </Column>
        <Column header="Failed" field="failed_requests" sortable class="num">
            <template #body="{ data }">
                <span :class="{ danger: data.failed_requests > 0 }">{{ formatCount(data.failed_requests) }}</span>
            </template>
        </Column>
        <Column header="Own key" field="team_key_requests" sortable class="num">
            <template #body="{ data }">
                <template v-if="data.team_key_requests > 0">
                    {{ formatCount(data.team_key_requests) }}
                    <span class="muted">{{ formatUsd(data.team_key_list_price_usd_micros) }}</span>
                </template>
                <span v-else class="muted">—</span>
            </template>
        </Column>
        <template v-if="$slots.expansion" #expansion="{ data }">
            <slot name="expansion" :row="data" />
        </template>
    </DataTable>
</template>

<script setup lang="ts" generic="Row extends UsageMetrics">
import Column from "primevue/column"
import DataTable from "primevue/datatable"
import { computed, ref } from "vue"

import { batchShare, formatCount, formatShare, formatTokens, formatUsd, marginRate } from "../logic/report"
import type { UsageMetrics } from "../types"

const props = defineProps<{
    rows: Row[]
    rowKey: string
    labelHeader: string
    label: (row: Row) => string
    nested?: boolean
    billingEnabled: boolean
}>()

defineSlots<{
    label?: (props: { row: Row }) => unknown
    expansion?: (props: { row: Row }) => unknown
}>()

const expandedRows = ref<Record<string, boolean>>({})

/**
 * Derived values get their own fields so the table can sort by them; rows without
 * hosted spend sort below every real batch share.
 */
const withSortFields = (row: Row) => ({
    ...row,
    total_tokens: row.input_tokens + row.output_tokens,
    batch_share: batchShare(row) ?? -1,
})

const sortableRows = computed(() => props.rows.map(withSortFields))
</script>

<style scoped>
.breakdown-table :deep(th:not(:first-child, :last-child)),
.breakdown-table :deep(td:not(:first-child, :last-child)) {
    padding-inline: 0.4375rem;
}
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
/* Nine columns only fit without scrolling when unsorted ones drop their icon. The first column keeps it as a hint. */
.breakdown-table :deep(th.num[aria-sort="none"] .p-datatable-sort-icon) {
    display: none;
}
.breakdown-table :deep(td.label-cell) {
    white-space: nowrap;
    font-weight: 500;
}
.breakdown-table.nested :deep(td.label-cell) {
    font-weight: 400;
}
.breakdown-table :deep(.p-datatable-row-expansion > td) {
    padding: 0 0 0 2.5rem;
    background: color-mix(in srgb, var(--p-content-hover-background) 40%, transparent);
}
.muted {
    margin-left: 0.3rem;
    color: var(--p-text-muted-color);
    font-size: 0.875rem;
}
.danger {
    color: var(--attention);
}
</style>
