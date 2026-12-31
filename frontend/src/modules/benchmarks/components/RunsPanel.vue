<template>
  <div class="runs-panel">
    <div class="panel-toolbar">
      <Button
        label="Start run"
        icon="pi pi-play"
        :disabled="datasets.length === 0 || pipelines.length === 0"
        @click="showStartDialog = true"
      />
      <Button
        :label="`Compare (${selectedRuns.length})`"
        icon="pi pi-clone"
        severity="secondary"
        :disabled="selectedRuns.length < 2 || selectedRuns.length > 4"
        @click="showCompareDialog = true"
      />
      <div class="blind-toggle">
        <ToggleSwitch v-model="isBlind" input-id="runs-blind-toggle" />
        <label for="runs-blind-toggle">Blind labels until reviewed</label>
      </div>
    </div>

    <Message v-if="statusMessage" severity="success" :closable="false" class="page-message">{{ statusMessage }}</Message>
    <p v-if="datasets.length === 0 || pipelines.length === 0" class="muted needs">
      A run needs at least one dataset and one pipeline.
    </p>

    <div v-if="runs.length === 0" class="page-state">
      <i class="pi pi-chart-bar" />
      <h3>No runs yet</h3>
      <p>Start a run to send real requests to the configured providers. Nothing runs automatically.</p>
    </div>

    <div v-else  class="table-container">
      <DataTable
        v-model:selection="selectedRuns"
        :value="runs"
        data-key="id"
        row-hover
        size="small"
        class="runs-table"
        @row-click="(event: { data: BenchmarkRun }) => emit('open-run', event.data.id)"
      >
        <Column selection-mode="multiple" style="width: 3rem" />
        <Column header="Status">
          <template #body="{ data }">
            <Tag :value="data.status" :severity="runStatusSeverity(data.status)" />
            <ProgressBar
              v-if="isRunActive(data)"
              :value="runProgressPercent(data)"
              class="progress"
              :show-value="false"
            />
            <span class="muted">{{ data.summary.finished }}/{{ data.summary.total }}</span>
          </template>
        </Column>
        <Column header="Dataset">
          <template #body="{ data }">
            <div>{{ data.dataset.name }} <span class="muted">v{{ data.dataset_version }}</span></div>
            <span class="muted">{{ data.split === "dev" ? "dev (not holdout)" : "test" }} · {{ directionLabel(data.direction) }}</span>
          </template>
        </Column>
        <Column header="Pipeline">
          <template #body="{ data }">
            <span class="wrap">{{ pipelineLabel(data, isBlindActive(data, isBlind)) }}</span>
          </template>
        </Column>
        <Column header="Judge">
          <template #body="{ data }">
            <span class="wrap">{{ data.judge.provider }} / {{ data.judge.model }}</span>
            <span class="muted"> rubric {{ data.judge.rubric_version }}</span>
          </template>
        </Column>
        <Column header="Acceptable">
          <template #body="{ data }">
            <strong>{{ formatShare(data.summary.effective.acceptable_rate) }}</strong>
            <div class="muted">
              {{ data.summary.reviewed === data.summary.total ? "fully reviewed" : `provisional · ${data.summary.reviewed} reviewed` }}
            </div>
          </template>
        </Column>
        <Column header="Major / critical">
          <template #body="{ data }">
            {{ formatShare(data.summary.effective.major_or_critical_rate) }}
          </template>
        </Column>
        <Column header="Failures">
          <template #body="{ data }">
            <span :class="{ warn: data.summary.execution_failures + data.summary.judge_failures > 0 }">
              {{ data.summary.execution_failures }} exec · {{ data.summary.judge_failures }} judge
            </span>
          </template>
        </Column>
        <Column header="Cost">
          <template #body="{ data }">
            <div>{{ formatCost(data.summary.usage.pipeline_cost) }}</div>
            <span class="muted">judge {{ formatCost(data.summary.usage.judge_cost) }}</span>
          </template>
        </Column>
        <Column header="Created">
          <template #body="{ data }">
            <span class="muted">{{ formatDateTime(data.created_at) }}</span>
          </template>
        </Column>
      </DataTable>
    </div>

    <StartRunDialog
      v-model:visible="showStartDialog"
      :team-slug="teamSlug"
      :setup="setup"
      :datasets="datasets"
      :pipelines="pipelines"
      @started="handleStarted"
    />
    <RunCompareDialog
      v-model:visible="showCompareDialog"
      :team-slug="teamSlug"
      :run-ids="selectedRuns.map((run) => run.id)"
      :is-blind="isBlind"
    />
  </div>
</template>

<script setup lang="ts">
import { ref, watch } from "vue";
import Button from "primevue/button";
import Column from "primevue/column";
import DataTable from "primevue/datatable";
import Message from "primevue/message";
import ProgressBar from "primevue/progressbar";
import Tag from "primevue/tag";
import ToggleSwitch from "primevue/toggleswitch";
import RunCompareDialog from "./RunCompareDialog.vue";
import StartRunDialog from "./StartRunDialog.vue";
import { directionLabel, formatCost, formatDateTime, formatShare, runStatusSeverity } from "../logic/format";
import { isBlindActive, isRunActive, pipelineLabel, runProgressPercent } from "../logic/overview";
import type { BenchmarkDataset, BenchmarkPipeline, BenchmarkRun, BenchmarkSetup } from "../types";

interface Props {
    teamSlug: string;
    setup: BenchmarkSetup;
    runs: BenchmarkRun[];
    datasets: BenchmarkDataset[];
    pipelines: BenchmarkPipeline[];
}

interface Emits {
    (event: "changed"): void;
    (event: "open-run", runId: string): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const selectedRuns = ref<BenchmarkRun[]>([]);
const showStartDialog = ref(false);
const showCompareDialog = ref(false);
const isBlind = defineModel<boolean>("blind", { default: false });
const statusMessage = ref<string | null>(null);

watch(
    () => props.teamSlug,
    () => {
        selectedRuns.value = [];
        statusMessage.value = null;
    },
);

watch(
    () => props.runs,
    (runs) => {
        const ids = new Set(runs.map((run) => run.id));
        selectedRuns.value = selectedRuns.value.filter((run) => ids.has(run.id));
    },
);

const handleStarted = (run: BenchmarkRun, message: string): void => {
    statusMessage.value = message;
    emit("changed");
    emit("open-run", run.id);
};
</script>

<style scoped>
.panel-toolbar {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.75rem;
    min-height: var(--bar-height);
    box-sizing: border-box;
    padding: 0.625rem var(--page-gutter);
    border-bottom: 1px solid var(--p-content-border-color);
}

.blind-toggle {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    margin-left: auto;
    font-size: 0.9375rem;
}

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.875rem;
}

.warn {
    color: var(--attention);
}

.wrap {
    overflow-wrap: anywhere;
}

.progress {
    height: 0.35rem;
    margin: 0.35rem 0 0.15rem 0;
}

.table-container {
    overflow-x: auto;
}

.needs {
    margin: 0;
    padding: 1rem var(--page-gutter);
}

.runs-table :deep(tr) {
    cursor: pointer;
}

@media (max-width: 720px) {
    .blind-toggle {
        margin-left: 0;
    }
}
</style>
