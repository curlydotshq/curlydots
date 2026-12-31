<template>
  <Drawer
    :visible="runId !== null"
    position="right"
    class="run-drawer"
    :pt="{ root: { style: 'width: min(1100px, 100vw)' } }"
    @update:visible="handleVisible"
  >
    <template #header>
      <div v-if="run" class="drawer-header">
        <h2>Run {{ run.id.slice(0, 8) }}</h2>
        <Tag :value="run.status" :severity="runStatusSeverity(run.status)" />
      </div>
      <span v-else>Run details</span>
    </template>

    <div v-if="isLoading && !run" class="loading-state"><ProgressSpinner /></div>
    <Message v-else-if="errorMessage && !run" severity="error" :closable="false">{{ errorMessage }}</Message>

    <div v-else-if="run" class="drawer-body">
      <div class="run-meta">
        <span><strong>Dataset</strong> {{ run.dataset.name }} v{{ run.dataset_version }}<template v-if="!run.dataset.still_exists"> (deleted)</template></span>
        <span><strong>Split</strong> {{ run.split === "dev" ? "dev (not holdout)" : "test (holdout)" }} · {{ directionLabel(run.direction) }}</span>
        <span><strong>Pipeline</strong> {{ pipelineLabel(run, hidesPipelineIdentity) }}</span>
        <span><strong>Judge</strong> {{ run.judge.provider }} / {{ run.judge.model }} · rubric {{ run.judge.rubric_version }}</span>
        <span class="muted">Created {{ formatDateTime(run.created_at) }}<template v-if="run.created_by"> by {{ run.created_by }}</template></span>
      </div>

      <div class="actions">
        <Button v-if="isRunActive(run)" label="Cancel run" icon="pi pi-stop" severity="danger" text :loading="isCancelling" @click="handleCancel" />
        <Button label="Export JSON" icon="pi pi-download" severity="secondary" text :loading="isExporting" @click="handleExport" />
        <div class="blind-toggle">
          <ToggleSwitch v-model="isBlind" input-id="drawer-blind-toggle" />
          <label for="drawer-blind-toggle">Blind mode</label>
        </div>
      </div>

      <Message v-if="runNeedsPolling(run)" severity="info" :closable="false" size="small">
        {{ run.summary.finished }} of {{ run.summary.total }} cases finished.
        {{ isRunActive(run) ? "This view refreshes while the run is in progress." : "The run was cancelled; cases already in progress are still finishing." }}
      </Message>
      <Message v-if="actionMessage" severity="success" :closable="false" size="small">{{ actionMessage }}</Message>
      <Message v-if="errorMessage" severity="error" :closable="false" size="small">{{ errorMessage }}</Message>

      <RunSummaryStats :summary="run.summary" />

      <div class="filters">
        <Select v-model="filters.verdict" :options="verdictOptions" option-label="label" option-value="value" placeholder="All outcomes" show-clear aria-label="Filter by outcome" />
        <Select v-model="filters.direction" :options="directionOptions" option-label="label" option-value="value" placeholder="All directions" show-clear aria-label="Filter by direction" />
        <div class="checkbox">
          <Checkbox v-model="filters.unreviewed" binary input-id="filter-unreviewed" />
          <label for="filter-unreviewed">Unreviewed only</label>
        </div>
      </div>

      <DataTable :value="results" data-key="id" size="small" row-hover class="results-table" @row-click="(event: { data: BenchmarkResult }) => (selectedResultId = event.data.id)">
        <template #empty><span class="muted">No results match these filters.</span></template>
        <Column header="#" style="width: 3rem">
          <template #body="{ data }">{{ data.position }}</template>
        </Column>
        <Column header="Source">
          <template #body="{ data }">
            <div class="text-cell">{{ data.case.source_text }}</div>
            <span class="muted">{{ data.case.external_id }} · {{ directionLabel(data.direction) }}</span>
          </template>
        </Column>
        <Column header="Final translation">
          <template #body="{ data }">
            <div v-if="data.final_translation" class="text-cell">{{ data.final_translation }}</div>
            <span v-else class="muted">{{ data.status === "failed" ? data.error_message : resultStatusLabel(data.status) }}</span>
          </template>
        </Column>
        <Column header="Outcome" style="width: 11rem">
          <template #body="{ data }">
            <Tag v-if="data.effective_verdict" :value="verdictLabel(data.effective_verdict)" :severity="verdictSeverity(data.effective_verdict)" />
            <Tag v-else :value="data.status === 'failed' ? `${data.failure_stage} failed` : resultStatusLabel(data.status)" :severity="data.status === 'failed' ? 'danger' : 'secondary'" />
            <div class="muted">{{ data.is_reviewed ? `human (model: ${verdictLabel(data.judge.verdict)})` : data.judge.verdict ? "model judge, provisional" : "" }}</div>
          </template>
        </Column>
        <Column header="" style="width: 6rem">
          <template #body="{ data }">
            <Button
              :label="data.is_reviewed ? 'Details' : 'Review'"
              size="small"
              severity="secondary"
              outlined
              :aria-label="`Review case ${data.case.external_id}`"
              @click.stop="selectedResultId = data.id"
            />
          </template>
        </Column>
      </DataTable>
    </div>

    <ResultReviewDialog
      :result="selectedResult"
      :team-slug="teamSlug"
      :run-id="runId"
      :is-blind="hidesPipelineIdentity"
      @close="selectedResultId = null"
      @changed="emit('changed')"
      @reviewed="handleReviewed"
    />
  </Drawer>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from "vue";
import Button from "primevue/button";
import Checkbox from "primevue/checkbox";
import Column from "primevue/column";
import DataTable from "primevue/datatable";
import Drawer from "primevue/drawer";
import Message from "primevue/message";
import ProgressSpinner from "primevue/progressspinner";
import Select from "primevue/select";
import Tag from "primevue/tag";
import ToggleSwitch from "primevue/toggleswitch";
import ResultReviewDialog from "./ResultReviewDialog.vue";
import RunSummaryStats from "./RunSummaryStats.vue";
import { cancelRun, exportRun, fetchRun } from "../api/benchmarks";
import { readApiError } from "../logic/apiErrors";
import { directionLabel, formatDateTime, resultStatusLabel, runStatusSeverity, verdictLabel, verdictSeverity } from "../logic/format";
import { downloadJson } from "../logic/importSample";
import { isBlindActive, isRunActive, pipelineLabel, runNeedsPolling } from "../logic/overview";
import usePolling from "../logic/usePolling";
import type { BenchmarkResult, BenchmarkRun, ResultFilters } from "../types";

interface Props {
    runId: string | null;
    teamSlug: string;
}

type Emits = (event: "close" | "changed") => void;

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const verdictOptions = [
    { label: "Acceptable", value: "acceptable" },
    { label: "Minor issues", value: "minor" },
    { label: "Major error", value: "major" },
    { label: "Critical error", value: "critical" },
    { label: "Needs context", value: "needs_context" },
    { label: "Failed", value: "failed" },
    { label: "Queued / running", value: "pending" },
    { label: "Cancelled", value: "cancelled" },
];
const directionOptions = [
    { label: "EN → DE", value: "en-de" },
    { label: "DE → EN", value: "de-en" },
];

const run = ref<BenchmarkRun | null>(null);
const results = ref<BenchmarkResult[]>([]);
const filters = reactive<ResultFilters>({ verdict: null, direction: null, unreviewed: false });
const selectedResultId = ref<string | null>(null);
const isLoading = ref(false);
const isCancelling = ref(false);
const isExporting = ref(false);
const isBlind = defineModel<boolean>("blind", { default: false });
const errorMessage = ref<string | null>(null);
const actionMessage = ref<string | null>(null);

let controller: AbortController | null = null;

const selectedResult = computed(() => results.value.find((result) => result.id === selectedResultId.value) ?? null);
const hidesPipelineIdentity = computed(() => run.value !== null && isBlindActive(run.value, isBlind.value));

const load = async (): Promise<void> => {
    const requestedRunId = props.runId;
    if (!requestedRunId) {
        return;
    }

    controller?.abort();
    controller = new AbortController();
    const { signal } = controller;
    isLoading.value = true;

    try {
        const response = await fetchRun({ teamSlug: props.teamSlug, runId: requestedRunId, filters, signal });
        if (requestedRunId === props.runId) {
            run.value = response.data.run;
            results.value = response.data.results;
            errorMessage.value = null;
        }
    } catch (error) {
        const details = await readApiError(error, "Failed to load the run.");
        if (!details.isAbort) {
            errorMessage.value = details.message;
        }
    } finally {
        if (!signal.aborted) {
            isLoading.value = false;
        }
    }
};

usePolling(() => props.runId !== null && run.value !== null && runNeedsPolling(run.value), load);

watch(
    () => [props.runId, props.teamSlug],
    () => {
        controller?.abort();
        run.value = null;
        results.value = [];
        selectedResultId.value = null;
        errorMessage.value = null;
        actionMessage.value = null;
        Object.assign(filters, { verdict: null, direction: null, unreviewed: false });
        void load();
    },
    { immediate: true },
);

watch(() => [filters.verdict, filters.direction, filters.unreviewed], () => void load());

const handleVisible = (visible: boolean): void => {
    if (!visible) {
        controller?.abort();
        emit("close");
    }
};

const handleCancel = async (): Promise<void> => {
    if (!props.runId) {
        return;
    }

    isCancelling.value = true;
    try {
        const response = await cancelRun(props.teamSlug, props.runId);
        actionMessage.value = response.message;
        await load();
        emit("changed");
    } catch (error) {
        const details = await readApiError(error, "Failed to cancel the run.");
        errorMessage.value = details.message;
    } finally {
        isCancelling.value = false;
    }
};

const handleExport = async (): Promise<void> => {
    if (!props.runId) {
        return;
    }

    isExporting.value = true;
    try {
        const response = await exportRun(props.teamSlug, props.runId);
        downloadJson(`benchmark-run-${props.runId}.json`, response.data);
    } catch (error) {
        const details = await readApiError(error, "Failed to export the run.");
        errorMessage.value = details.message;
    } finally {
        isExporting.value = false;
    }
};

const handleReviewed = async (updated: BenchmarkResult, message: string): Promise<void> => {
    results.value = results.value.map((result) => (result.id === updated.id ? updated : result));
    actionMessage.value = message;
    await load();
    emit("changed");
};

onBeforeUnmount(() => controller?.abort());
</script>

<style scoped>
.drawer-header {
    display: flex;
    align-items: center;
    gap: 0.75rem;
}

.drawer-header h2 {
    margin: 0;
    font-size: 1.15rem;
}

.loading-state {
    display: flex;
    justify-content: center;
    padding: 3rem 0;
}

.drawer-body {
    display: flex;
    flex-direction: column;
    gap: 1rem;
}

.run-meta {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    font-size: 0.9375rem;
    overflow-wrap: anywhere;
}

.run-meta strong {
    margin-right: 0.35rem;
}

.actions,
.filters {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
}

.blind-toggle,
.checkbox {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.9375rem;
}

.blind-toggle {
    margin-left: auto;
}

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.875rem;
}

.text-cell {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.results-table :deep(tbody tr) {
    cursor: pointer;
}

.results-table :deep(tbody tr:hover) {
    background: var(--p-highlight-background);
}
</style>
