import type { BenchmarkDataset, BenchmarkPipeline, BenchmarkRun, BenchmarkSetup } from "../types"

interface SetupChecklistItem {
  key: string
  label: string
  done: boolean
  hint: string
}

const configuredProviders = (setup: BenchmarkSetup | null): string[] =>
  setup?.providers.filter((provider) => provider.configured).map((provider) => provider.key) ?? []

const setupChecklist = (
  setup: BenchmarkSetup | null,
  datasets: BenchmarkDataset[],
  pipelines: BenchmarkPipeline[],
): SetupChecklistItem[] => [
  {
    key: "dataset",
    label: "Dataset with cases",
    done: datasets.some((dataset) => dataset.case_count > 0),
    hint: "Import JSON/JSONL cases.",
  },
  {
    key: "pipeline",
    label: "Pipeline",
    done: pipelines.length > 0,
    hint: "Create a pipeline from the single-model or draft + review preset.",
  },
  {
    key: "provider",
    label: "Provider credentials on the server",
    done: configuredProviders(setup).length > 0,
    hint: "Add an API key for at least one provider to the server environment. Keys never reach the browser.",
  },
]

/**
 * Picks the most recent completed run for the overview; never invents numbers when none exist.
 */
const latestCompletedRun = (runs: BenchmarkRun[]): BenchmarkRun | null =>
  runs.find((run) => run.status === "completed") ?? null

/**
 * Whether the run itself is still pending or running (e.g. whether it can be cancelled).
 */
const isRunActive = (run: Pick<BenchmarkRun, "status">): boolean => run.status === "pending" || run.status === "running"

/**
 * Whether the UI should keep refreshing the run: active runs, but also cancelled runs
 * whose in-flight cases are still queued or processing and will update usage and outcomes.
 */
const runNeedsPolling = (run: Pick<BenchmarkRun, "status" | "summary">): boolean =>
  isRunActive(run) || run.summary.status_counts.pending + run.summary.status_counts.processing > 0

const runProgressPercent = (run: BenchmarkRun): number =>
  run.summary.total === 0 ? 0 : Math.round((run.summary.finished / run.summary.total) * 100)

/**
 * Blind mode hides generating pipeline and model identity until every case is reviewed.
 */
const isBlindActive = (run: Pick<BenchmarkRun, "summary">, blind: boolean): boolean =>
  blind && run.summary.reviewed < run.summary.total

const pipelineLabel = (run: BenchmarkRun, blind: boolean): string => {
  if (blind) {
    return `Pipeline ${run.pipeline.id.slice(0, 6)}`
  }

  const models = run.pipeline.stages.map((stage) => stage.model).join(" → ")
  return `${run.pipeline.name} v${run.pipeline.version} (${models})`
}

export type { SetupChecklistItem }
export {
  configuredProviders,
  isBlindActive,
  isRunActive,
  latestCompletedRun,
  pipelineLabel,
  runNeedsPolling,
  runProgressPercent,
  setupChecklist,
}
