import { computed, onBeforeUnmount, ref, watch } from "vue"
import type { Ref } from "vue"
import { fetchDatasets, fetchPipelines, fetchRuns, fetchSetup } from "../api/benchmarks"
import type { BenchmarkDataset, BenchmarkPipeline, BenchmarkRun, BenchmarkSetup } from "../types"
import { readApiError } from "./apiErrors"
import { runNeedsPolling } from "./overview"
import usePolling from "./usePolling"

/**
 * Team-scoped benchmark state. Switching teams aborts in-flight requests and clears
 * all data so nothing from the previous team is ever shown.
 */
const useBenchmarkWorkspace = (teamSlug: Ref<string>) => {
  const setup = ref<BenchmarkSetup | null>(null)
  const datasets = ref<BenchmarkDataset[]>([])
  const pipelines = ref<BenchmarkPipeline[]>([])
  const runs = ref<BenchmarkRun[]>([])
  const isLoading = ref(false)
  const loadError = ref<string | null>(null)

  let controller: AbortController | null = null

  const freshSignal = (): AbortSignal => {
    controller?.abort()
    controller = new AbortController()
    return controller.signal
  }

  const currentSignal = (): AbortSignal | undefined => controller?.signal

  const reset = (): void => {
    controller?.abort()
    controller = null
    setup.value = null
    datasets.value = []
    pipelines.value = []
    runs.value = []
    loadError.value = null
  }

  const loadAll = async (): Promise<void> => {
    const slug = teamSlug.value
    if (!slug) {
      return
    }

    const signal = freshSignal()
    isLoading.value = true
    loadError.value = null

    try {
      const [setupResponse, datasetResponse, pipelineResponse, runResponse] = await Promise.all([
        fetchSetup(slug, signal),
        fetchDatasets(slug, signal),
        fetchPipelines(slug, signal),
        fetchRuns(slug, signal),
      ])

      if (signal.aborted) {
        return
      }

      setup.value = setupResponse.data
      datasets.value = datasetResponse.data
      pipelines.value = pipelineResponse.data
      runs.value = runResponse.data
    } catch (error) {
      const details = await readApiError(error, "Failed to load benchmarks.")
      if (!details.isAbort && !signal.aborted) {
        loadError.value = details.message
      }
    } finally {
      if (!signal.aborted) {
        isLoading.value = false
      }
    }
  }

  const reportReloadError = async (error: unknown, fallback: string): Promise<void> => {
    const details = await readApiError(error, fallback)
    if (!details.isAbort) {
      loadError.value = details.message
    }
  }

  const reloadDatasets = async (): Promise<void> => {
    const slug = teamSlug.value
    try {
      const response = await fetchDatasets(slug, currentSignal())
      if (slug === teamSlug.value) {
        datasets.value = response.data
        loadError.value = null
      }
    } catch (error) {
      await reportReloadError(error, "Failed to refresh datasets.")
    }
  }

  const reloadPipelines = async (): Promise<void> => {
    const slug = teamSlug.value
    try {
      const response = await fetchPipelines(slug, currentSignal())
      if (slug === teamSlug.value) {
        pipelines.value = response.data
        loadError.value = null
      }
    } catch (error) {
      await reportReloadError(error, "Failed to refresh pipelines.")
    }
  }

  const reloadRuns = async (): Promise<void> => {
    const slug = teamSlug.value
    try {
      const response = await fetchRuns(slug, currentSignal())
      if (slug === teamSlug.value) {
        runs.value = response.data
      }
    } catch (error) {
      await reportReloadError(error, "Failed to refresh runs.")
    }
  }

  /**
   * After a review or cancellation in the run drawer. Reviews can approve references,
   * which bumps the live dataset version and reference list, so datasets reload too.
   */
  const reloadAfterRunChange = async (): Promise<void> => {
    await Promise.all([reloadRuns(), reloadDatasets()])
  }

  const hasRunsToPoll = computed(() => runs.value.some((run) => runNeedsPolling(run)))

  usePolling(hasRunsToPoll, reloadRuns)

  watch(
    teamSlug,
    () => {
      reset()
      void loadAll()
    },
    { immediate: true },
  )

  onBeforeUnmount(() => {
    controller?.abort()
  })

  return {
    setup,
    datasets,
    pipelines,
    runs,
    isLoading,
    loadError,
    hasRunsToPoll,
    reloadAfterRunChange,
    loadAll,
    reloadDatasets,
    reloadPipelines,
    reloadRuns,
  }
}

type BenchmarkWorkspace = ReturnType<typeof useBenchmarkWorkspace>

export type { BenchmarkWorkspace }
export default useBenchmarkWorkspace
