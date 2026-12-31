<template>
  <div class="cases-table">
    <div class="filters">
      <Select
        v-model="filters.direction"
        :options="directionOptions"
        option-label="label"
        option-value="value"
        placeholder="All directions"
        show-clear
        aria-label="Filter by direction"
      />
      <Select
        v-model="filters.split"
        :options="splitOptions"
        option-label="label"
        option-value="value"
        placeholder="All splits"
        show-clear
        aria-label="Filter by split"
      />
      <Select
        v-model="filters.domain"
        :options="domains"
        placeholder="All domains"
        show-clear
        aria-label="Filter by domain"
      />
      <InputText v-model="filters.search" placeholder="Search id or source…" aria-label="Search cases" />
    </div>

    <Message v-if="errorMessage" severity="error" :closable="false">{{ errorMessage }}</Message>

    <DataTable
      :value="cases"
      :loading="isLoading"
      data-key="id"
      size="small"
      class="table"
      row-hover
      :row-class="() => 'case-row'"
      table-style="min-width: 44rem"
      @row-click="(event) => openCase(event.data)"
    >
      <template #empty>
        <span v-if="!isLoading" class="muted">No cases match these filters.</span>
      </template>
      <Column header="Case" style="min-width: 14rem">
        <template #body="{ data }">
          <button type="button" class="case-id" :aria-label="`Open case ${data.external_id}`" @click.stop="openCase(data)">
            {{ data.external_id }}
          </button>
          <div class="tags">
            <Tag :value="directionLabel(data.direction)" severity="secondary" />
            <Tag :value="data.split" severity="secondary" />
            <Tag :value="data.domain" severity="secondary" />
            <Tag v-if="data.formality" :value="data.formality" severity="contrast" />
          </div>
        </template>
      </Column>
      <Column header="Source">
        <template #body="{ data }">
          <span class="text-cell">{{ data.source_text }}</span>
        </template>
      </Column>
      <Column header="References">
        <template #body="{ data }">
          <span class="text-cell">{{ data.references[0]?.text }}</span>
          <span v-if="data.references.length > 1" class="muted"> +{{ data.references.length - 1 }} more</span>
        </template>
      </Column>
    </DataTable>

    <Paginator
      v-if="pagination && pagination.total > pagination.per_page"
      :rows="pagination.per_page"
      :total-records="pagination.total"
      :first="(pagination.current_page - 1) * pagination.per_page"
      @page="(event) => load(event.page + 1)"
    />

    <CaseDetailDialog
      :team-slug="teamSlug"
      :dataset-id="datasetId"
      :benchmark-case="openedCase"
      @close="openedCase = null"
      @updated="handleCaseUpdated"
    />
  </div>
</template>

<script setup lang="ts">
import { onBeforeUnmount, reactive, ref, watch } from "vue";
import Column from "primevue/column";
import DataTable from "primevue/datatable";
import InputText from "primevue/inputtext";
import Message from "primevue/message";
import Paginator from "primevue/paginator";
import Select from "primevue/select";
import Tag from "primevue/tag";
import CaseDetailDialog from "./CaseDetailDialog.vue";
import { fetchDataset } from "../api/benchmarks";
import { readApiError } from "../logic/apiErrors";
import { directionLabel } from "../logic/format";
import { isSameCaseSource, reloadPage } from "../logic/casePagination";
import { replaceCase } from "../logic/caseReferenceEditor";
import type { BenchmarkCase, DatasetDetail } from "../types";

interface Props {
    teamSlug: string;
    datasetId: string;
    refreshKey: number;
    datasetVersion: number;
}

type Emits = (event: "changed", message?: string) => void;

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const directionOptions = [
    { label: "EN → DE", value: "en-de" },
    { label: "DE → EN", value: "de-en" },
];
const splitOptions = [
    { label: "test (holdout)", value: "test" },
    { label: "dev", value: "dev" },
];

const filters = reactive({
    direction: null as string | null,
    split: null as string | null,
    domain: null as string | null,
    search: "",
});

const cases = ref<BenchmarkCase[]>([]);
const domains = ref<string[]>([]);
const pagination = ref<DatasetDetail["pagination"] | null>(null);
const openedCase = ref<BenchmarkCase | null>(null);
const isLoading = ref(false);
const errorMessage = ref<string | null>(null);

let controller: AbortController | null = null;
let searchTimer: ReturnType<typeof setTimeout> | null = null;

const load = async (page = 1): Promise<void> => {
    controller?.abort();
    controller = new AbortController();
    const { signal } = controller;

    isLoading.value = true;
    errorMessage.value = null;

    try {
        const response = await fetchDataset({
            teamSlug: props.teamSlug,
            datasetId: props.datasetId,
            query: {
                direction: filters.direction,
                split: filters.split,
                domain: filters.domain,
                search: filters.search.trim() || null,
                page,
            },
            signal,
        });
        cases.value = response.data.cases;
        domains.value = response.data.dataset.domains;
        pagination.value = response.data.pagination;
        const openedId = openedCase.value?.id;
        openedCase.value = response.data.cases.find((item) => item.id === openedId) ?? openedCase.value;
    } catch (error) {
        const details = await readApiError(error, "Failed to load cases.");
        if (!details.isAbort) {
            errorMessage.value = details.message;
        }
    } finally {
        if (!signal.aborted) {
            isLoading.value = false;
        }
    }
};

const openCase = (benchmarkCase: BenchmarkCase): void => {
    openedCase.value = benchmarkCase;
};

const handleCaseUpdated = (updated: BenchmarkCase, message: string): void => {
    const isOpened = openedCase.value?.id === updated.id;
    if (!isOpened && !cases.value.some((item) => item.id === updated.id)) {
        return;
    }

    cases.value = replaceCase(cases.value, updated);
    if (isOpened) {
        openedCase.value = updated;
    }
    emit("changed", message);
};

watch(
    () => [props.teamSlug, props.datasetId, props.refreshKey, props.datasetVersion] as const,
    ([teamSlug, datasetId], previous) => {
        const source = { teamSlug, datasetId };
        const previousSource = previous ? { teamSlug: previous[0], datasetId: previous[1] } : undefined;
        if (!isSameCaseSource(source, previousSource)) {
            openedCase.value = null;
        }
        void load(reloadPage(source, previousSource, pagination.value));
    },
    { immediate: true },
);

watch(
    () => [filters.direction, filters.split, filters.domain],
    () => void load(),
);

watch(
    () => filters.search,
    () => {
        if (searchTimer) {
            clearTimeout(searchTimer);
        }
        searchTimer = setTimeout(() => void load(), 300);
    },
);

onBeforeUnmount(() => {
    controller?.abort();
    if (searchTimer) {
        clearTimeout(searchTimer);
    }
});
</script>

<style scoped>

.filters {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.75rem;
    min-height: var(--bar-height);
    box-sizing: border-box;
    padding: 0.625rem var(--page-gutter);
    border-bottom: 1px solid var(--p-content-border-color);
    border-top: 1px solid var(--p-content-border-color);
}

.filters > * {
    min-width: 10rem;
}

.case-id {
    padding: 0;
    border: 0;
    background: none;
    color: var(--p-primary-color);
    font-family: var(--font-mono);
    font-size: 0.875rem;
    white-space: nowrap;
    text-decoration: underline;
    text-underline-offset: 0.2em;
    cursor: pointer;
}

.case-id:focus-visible {
    outline: 2px solid var(--p-primary-color);
    outline-offset: 2px;
    border-radius: var(--p-content-border-radius);
}

.table :deep(.case-row) {
    cursor: pointer;
}

.table :deep(.case-row:hover) {
    background: var(--p-datatable-row-hover-background, var(--p-surface-800));
}

.tags {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
    margin-top: 0.35rem;
}

.tags :deep(.p-tag) {
    white-space: nowrap;
}

.table :deep(.p-datatable-table-container) {
    overflow-x: auto;
}

.text-cell {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.muted {
    font-size: 0.9375rem;
    color: var(--p-text-muted-color);
}
</style>
