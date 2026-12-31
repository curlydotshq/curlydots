<template>
  <Dialog
    :visible="visible"
    modal
    header="Compare runs"
    :style="{ width: '64rem' }"
    :breakpoints="{ '960px': '95vw' }"
    @update:visible="emit('update:visible', $event)"
  >
    <div v-if="isLoading" class="loading-state"><ProgressSpinner /></div>
    <Message v-else-if="errorMessage" severity="error" :closable="false">{{ errorMessage }}</Message>

    <div v-else-if="comparison" class="compare">
      <Message v-if="!comparison.compatibility.compatible" severity="warn" :closable="false">
        These runs are not comparable and must not be ranked against each other:
        <ul>
          <li v-for="reason in comparison.compatibility.reasons" :key="reason">{{ reason }}</li>
        </ul>
      </Message>
      <Message v-else severity="success" :closable="false">
        Same frozen case set, dataset version, judge and rubric. Differences reflect the pipelines (and judge variance).
      </Message>
      <Message v-for="warning in comparison.compatibility.warnings" :key="warning" severity="info" :closable="false">
        {{ warning }}
      </Message>

      <div class="table-container">
        <table class="compare-table">
          <thead>
            <tr>
              <th>Metric</th>
              <th v-for="run in comparison.runs" :key="run.id">
                {{ pipelineLabel(run, isBlindActive(run, isBlind)) }}
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in rows" :key="row.label">
              <td>{{ row.label }}</td>
              <td v-for="run in comparison.runs" :key="run.id">{{ row.value(run) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="muted">Shares are of all cases in each run; failed and unjudged cases count against “acceptable”.</p>
    </div>
  </Dialog>
</template>

<script setup lang="ts">
import Dialog from "primevue/dialog"
import Message from "primevue/message"
import ProgressSpinner from "primevue/progressspinner"
import { ref, watch } from "vue"

import { compareRuns } from "../api/benchmarks"
import { readApiError } from "../logic/apiErrors"
import { directionLabel, formatCost, formatLatency, formatShare } from "../logic/format"
import { isBlindActive, pipelineLabel } from "../logic/overview"
import type { BenchmarkRun, RunComparison } from "../types"

interface Props {
  visible: boolean
  teamSlug: string
  runIds: string[]
  isBlind: boolean
}

type Emits = (event: "update:visible", value: boolean) => void

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

const comparison = ref<RunComparison | null>(null)
const isLoading = ref(false)
const errorMessage = ref<string | null>(null)

let controller: AbortController | null = null

const rows: { label: string; value: (run: BenchmarkRun) => string }[] = [
  {
    label: "Dataset",
    value: (run) => `${run.dataset.name} v${run.dataset_version} · ${run.split} · ${directionLabel(run.direction)}`,
  },
  { label: "Judge", value: (run) => `${run.judge.provider} / ${run.judge.model} (rubric ${run.judge.rubric_version})` },
  { label: "Cases", value: (run) => String(run.summary.total) },
  { label: "Acceptable", value: (run) => formatShare(run.summary.effective.acceptable_rate) },
  { label: "Major or critical", value: (run) => formatShare(run.summary.effective.major_or_critical_rate) },
  { label: "Minor", value: (run) => String(run.summary.effective.counts.minor) },
  { label: "Needs context", value: (run) => String(run.summary.effective.counts.needs_context) },
  { label: "Unjudged / failed", value: (run) => String(run.summary.effective.counts.unjudged) },
  { label: "Human-reviewed", value: (run) => `${run.summary.reviewed} of ${run.summary.total}` },
  { label: "Pipeline cost", value: (run) => formatCost(run.summary.usage.pipeline_cost) },
  { label: "Avg pipeline latency", value: (run) => formatLatency(run.summary.usage.avg_pipeline_latency_ms) },
]

const load = async (): Promise<void> => {
  controller?.abort()
  controller = new AbortController()
  const { signal } = controller

  isLoading.value = true
  errorMessage.value = null
  comparison.value = null

  try {
    const response = await compareRuns(props.teamSlug, props.runIds, signal)
    comparison.value = response.data
  } catch (error) {
    const details = await readApiError(error, "Failed to compare runs.")
    if (!details.isAbort) {
      errorMessage.value = details.message
    }
  } finally {
    if (!signal.aborted) {
      isLoading.value = false
    }
  }
}

watch(
  () => props.visible,
  (visible) => {
    if (visible) {
      void load()
      return
    }

    controller?.abort()
  },
)
</script>

<style scoped>
.compare {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.loading-state {
  display: flex;
  justify-content: center;
  padding: 2rem 0;
}

.table-container {
  overflow-x: auto;
}

.compare-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.9375rem;
}

.compare-table th,
.compare-table td {
  text-align: left;
  padding: 0.5rem 0.75rem;
  border-bottom: 1px solid var(--p-content-border-color);
  vertical-align: top;
  overflow-wrap: anywhere;
}

.compare-table td:first-child {
  color: var(--p-text-muted-color);
  white-space: nowrap;
}

@media (max-width: 767px) {
  .compare-table th,
  .compare-table td {
    min-width: 5.5rem;
    padding-inline: 0 0.75rem;
  }

  .compare-table td:first-child {
    white-space: normal;
    overflow-wrap: normal;
  }
}

.muted {
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
  margin: 0;
}
</style>
