<template>
    <DataTable :value="failures" row-hover class="failures-table">
        <Column header="Provider / model">
            <template #body="{ data }">{{ data.provider }} / {{ data.model }}</template>
        </Column>
        <Column header="Error">
            <template #body="{ data }"><Tag :value="data.error_code ?? 'unknown'" severity="secondary" /></template>
        </Column>
        <Column header="Requests" class="num">
            <template #body="{ data }">{{ formatCount(data.requests) }}</template>
        </Column>
        <Column header="Last failure" class="num">
            <template #body="{ data }">{{ formatDateTime(data.last_failed_at) }}</template>
        </Column>
    </DataTable>
</template>

<script setup lang="ts">
import Column from "primevue/column"
import DataTable from "primevue/datatable"
import Tag from "primevue/tag"

import { formatCount } from "../logic/report"
import type { FailureGroup } from "../types"

defineProps<{
    failures: FailureGroup[]
}>()

const formatDateTime = (value: string): string =>
    new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeStyle: "short" }).format(new Date(value))
</script>

<style scoped>
.failures-table :deep(td.num),
.failures-table :deep(th.num) {
    text-align: right;
    font-family: var(--font-mono);
    font-size: 0.875rem;
}
.failures-table :deep(th.num .p-datatable-column-header-content) {
    justify-content: flex-end;
}
</style>
