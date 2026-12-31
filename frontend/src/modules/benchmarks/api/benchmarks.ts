import api from "../../../api"
import type {
  ApiEnvelope,
  BenchmarkCase,
  BenchmarkDataset,
  BenchmarkPipeline,
  BenchmarkResult,
  BenchmarkRun,
  BenchmarkSetup,
  DatasetDetail,
  Formality,
  PipelineStage,
  ResultFilters,
  RunComparison,
  RunDetail,
  Split,
  Verdict,
} from "../types"

interface DatasetMetadataPayload {
  name: string
  description?: string | null
  source_url?: string | null
  license?: string | null
  provenance?: string | null
}

interface ImportPayload extends Partial<DatasetMetadataPayload> {
  format: "json" | "jsonl" | null
  content?: string
  file?: File | null
}

interface CasePayload {
  id: string
  source_language: string
  target_language: string
  source: string
  references: string[]
  domain?: string | null
  split?: Split
  formality?: Formality | null
  instructions?: string | null
  context?: string | null
  code_context?: string | null
}

interface PipelinePayload {
  name: string
  description?: string | null
  stages: PipelineStage[]
}

interface RunPayload {
  dataset_id: string
  pipeline_id: string
  judge_provider: string
  judge_model: string
  judge_input_price_per_million: number | null
  judge_output_price_per_million: number | null
  split: Split
  direction: "all" | "en-de" | "de-en"
  max_cases: number | null
}

interface ReviewPayload {
  decision: Verdict
  notes: string | null
  preference_only: boolean
  approve_reference: boolean
  reference_text: string | null
}

interface DatasetQuery {
  direction?: string | null
  split?: string | null
  domain?: string | null
  search?: string | null
  page?: number
}

interface FetchDatasetOptions {
  teamSlug: string
  datasetId: string
  query: DatasetQuery
  signal?: AbortSignal
}

interface ReferenceTarget {
  teamSlug: string
  datasetId: string
  caseId: string
  referenceId: string
}

interface ReferenceChangeOptions extends ReferenceTarget {
  expectedText: string
}

interface UpdateReferenceOptions extends ReferenceChangeOptions {
  text: string
}

interface AddReferenceOptions {
  teamSlug: string
  datasetId: string
  caseId: string
  text: string
}

interface FetchRunOptions {
  teamSlug: string
  runId: string
  filters: ResultFilters
  signal?: AbortSignal
}

interface StoreReviewOptions {
  teamSlug: string
  runId: string
  resultId: string
  payload: ReviewPayload
}

type QueryValue = string | number | boolean | null | undefined

const base = (teamSlug: string): string => `api/teams/${teamSlug}/benchmarks`

const compactParams = (params: Record<string, QueryValue>): Record<string, string> => {
  const result: Record<string, string> = {}

  for (const [key, value] of Object.entries(params)) {
    if (value === null || value === undefined || value === "" || value === false) {
      continue
    }

    result[key] = value === true ? "1" : String(value)
  }

  return result
}

const fetchSetup = async (teamSlug: string, signal?: AbortSignal): Promise<ApiEnvelope<BenchmarkSetup>> =>
  api.get(`${base(teamSlug)}/setup`, { signal }).json<ApiEnvelope<BenchmarkSetup>>()

const fetchDatasets = async (teamSlug: string, signal?: AbortSignal): Promise<ApiEnvelope<BenchmarkDataset[]>> =>
  api.get(`${base(teamSlug)}/datasets`, { signal }).json<ApiEnvelope<BenchmarkDataset[]>>()

const fetchDataset = async (options: FetchDatasetOptions): Promise<ApiEnvelope<DatasetDetail>> =>
  api
    .get(`${base(options.teamSlug)}/datasets/${options.datasetId}`, {
      searchParams: compactParams({ ...options.query }),
      signal: options.signal,
    })
    .json<ApiEnvelope<DatasetDetail>>()

const createDataset = async (teamSlug: string, payload: DatasetMetadataPayload): Promise<ApiEnvelope<BenchmarkDataset>> =>
  api.post(`${base(teamSlug)}/datasets`, { json: payload }).json<ApiEnvelope<BenchmarkDataset>>()

const importDataset = async (
  teamSlug: string,
  targetDatasetId: string | null,
  payload: ImportPayload,
): Promise<ApiEnvelope<BenchmarkDataset>> => {
  const body = new FormData()

  for (const [key, value] of Object.entries(payload)) {
    if (value instanceof File) {
      body.append(key, value)
    } else if (typeof value === "string" && value.trim() !== "") {
      body.append(key, value)
    }
  }

  const url = targetDatasetId ? `${base(teamSlug)}/datasets/${targetDatasetId}/import` : `${base(teamSlug)}/datasets/import`

  return api.post(url, { body }).json<ApiEnvelope<BenchmarkDataset>>()
}

const createCase = async (teamSlug: string, datasetId: string, payload: CasePayload): Promise<ApiEnvelope<BenchmarkCase>> =>
  api.post(`${base(teamSlug)}/datasets/${datasetId}/cases`, { json: payload }).json<ApiEnvelope<BenchmarkCase>>()

const referenceUrl = (options: ReferenceTarget): string =>
  `${base(options.teamSlug)}/datasets/${options.datasetId}/cases/${options.caseId}/references/${options.referenceId}`

const verifyReference = async (options: ReferenceChangeOptions): Promise<ApiEnvelope<BenchmarkCase>> =>
  api
    .post(`${referenceUrl(options)}/verify`, { json: { expected_text: options.expectedText } })
    .json<ApiEnvelope<BenchmarkCase>>()

const addReference = async (options: AddReferenceOptions): Promise<ApiEnvelope<BenchmarkCase>> =>
  api
    .post(`${base(options.teamSlug)}/datasets/${options.datasetId}/cases/${options.caseId}/references`, {
      json: { text: options.text },
    })
    .json<ApiEnvelope<BenchmarkCase>>()

const updateReference = async (options: UpdateReferenceOptions): Promise<ApiEnvelope<BenchmarkCase>> =>
  api
    .put(referenceUrl(options), { json: { text: options.text, expected_text: options.expectedText } })
    .json<ApiEnvelope<BenchmarkCase>>()

const removeReference = async (options: ReferenceChangeOptions): Promise<ApiEnvelope<BenchmarkCase>> =>
  api.delete(referenceUrl(options), { json: { expected_text: options.expectedText } }).json<ApiEnvelope<BenchmarkCase>>()

const fetchPipelines = async (teamSlug: string, signal?: AbortSignal): Promise<ApiEnvelope<BenchmarkPipeline[]>> =>
  api.get(`${base(teamSlug)}/pipelines`, { signal }).json<ApiEnvelope<BenchmarkPipeline[]>>()

const savePipeline = async (
  teamSlug: string,
  pipelineId: string | null,
  payload: PipelinePayload,
): Promise<ApiEnvelope<BenchmarkPipeline>> =>
  pipelineId
    ? api.put(`${base(teamSlug)}/pipelines/${pipelineId}`, { json: payload }).json<ApiEnvelope<BenchmarkPipeline>>()
    : api.post(`${base(teamSlug)}/pipelines`, { json: payload }).json<ApiEnvelope<BenchmarkPipeline>>()

const deletePipeline = async (teamSlug: string, pipelineId: string): Promise<ApiEnvelope<{ id: string }>> =>
  api.delete(`${base(teamSlug)}/pipelines/${pipelineId}`).json<ApiEnvelope<{ id: string }>>()

const fetchRuns = async (teamSlug: string, signal?: AbortSignal): Promise<ApiEnvelope<BenchmarkRun[]>> =>
  api.get(`${base(teamSlug)}/runs`, { signal }).json<ApiEnvelope<BenchmarkRun[]>>()

const startRun = async (teamSlug: string, payload: RunPayload): Promise<ApiEnvelope<BenchmarkRun>> =>
  api.post(`${base(teamSlug)}/runs`, { json: payload }).json<ApiEnvelope<BenchmarkRun>>()

const fetchRun = async (options: FetchRunOptions): Promise<ApiEnvelope<RunDetail>> =>
  api
    .get(`${base(options.teamSlug)}/runs/${options.runId}`, {
      searchParams: compactParams({
        verdict: options.filters.verdict,
        direction: options.filters.direction,
        unreviewed: options.filters.unreviewed,
      }),
      signal: options.signal,
    })
    .json<ApiEnvelope<RunDetail>>()

const cancelRun = async (teamSlug: string, runId: string): Promise<ApiEnvelope<BenchmarkRun>> =>
  api.post(`${base(teamSlug)}/runs/${runId}/cancel`).json<ApiEnvelope<BenchmarkRun>>()

const exportRun = async (teamSlug: string, runId: string): Promise<ApiEnvelope<unknown>> =>
  api.get(`${base(teamSlug)}/runs/${runId}/export`).json<ApiEnvelope<unknown>>()

const compareRuns = async (teamSlug: string, runIds: string[], signal?: AbortSignal): Promise<ApiEnvelope<RunComparison>> => {
  const searchParams = new URLSearchParams()

  for (const runId of runIds) {
    searchParams.append("runs[]", runId)
  }

  return api.get(`${base(teamSlug)}/runs/compare`, { searchParams, signal }).json<ApiEnvelope<RunComparison>>()
}

const storeReview = async (options: StoreReviewOptions): Promise<ApiEnvelope<BenchmarkResult>> =>
  api
    .post(`${base(options.teamSlug)}/runs/${options.runId}/results/${options.resultId}/reviews`, { json: options.payload })
    .json<ApiEnvelope<BenchmarkResult>>()

export type { CasePayload, DatasetMetadataPayload, DatasetQuery, ImportPayload, PipelinePayload, ReviewPayload, RunPayload }
export {
  addReference,
  cancelRun,
  compareRuns,
  createCase,
  createDataset,
  deletePipeline,
  exportRun,
  fetchDataset,
  fetchDatasets,
  fetchPipelines,
  fetchRun,
  fetchRuns,
  fetchSetup,
  importDataset,
  removeReference,
  savePipeline,
  startRun,
  storeReview,
  updateReference,
  verifyReference,
}
