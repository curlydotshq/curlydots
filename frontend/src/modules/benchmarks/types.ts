type Verdict = "acceptable" | "minor" | "major" | "critical" | "needs_context"
type RunStatus = "pending" | "running" | "completed" | "cancelled"
type ResultStatus = "pending" | "processing" | "completed" | "failed" | "cancelled"
type Split = "dev" | "test"
type Direction = "en-de" | "de-en"
type StageRole = "translate" | "review"
type ReferenceStatus = "unverified" | "human_verified"
type Formality = "formal" | "informal"
type CaseMetadata = Record<string, string | number | boolean | null>

interface ApiEnvelope<TData> {
  data: TData
  message: string | null
}

interface ProviderReadiness {
  key: string
  configured: boolean
}

interface PipelineStage {
  role: StageRole
  provider: string
  model: string
  instructions: string | null
  input_price_per_million: number | null
  output_price_per_million: number | null
}

interface PipelinePreset {
  key: string
  name: string
  description: string
  stages: PipelineStage[]
}

interface BenchmarkSetup {
  providers: ProviderReadiness[]
  default_provider: string
  default_model: string
  presets: PipelinePreset[]
  limits: {
    max_cases_per_run: number
    default_cases_per_run: number
    max_stages: number
    import_max_bytes: number
    import_max_cases: number
  }
  directions: Direction[]
  verdicts: Verdict[]
  error_categories: string[]
  rubric_version: string
  queue: {
    connection: string
    queue: string
    driver: string
    is_sync: boolean
    supports_async: boolean
    unsupported_reason: string | null
    job_timeout_seconds: number
    retry_after_seconds: number
    worker_command: string
  }
}

interface DatasetChange {
  version: number
  change: string
  summary: string
  user_id: string | null
  user_name: string | null
  at: string
  details?: Record<string, unknown>
}

interface BenchmarkDataset {
  id: string
  name: string
  description: string | null
  version: number
  source_url: string | null
  license: string | null
  provenance: string | null
  case_count: number
  directions: Record<string, number>
  splits: Record<string, number>
  domains: string[]
  reference_status: "none" | "unverified" | "human_verified" | "mixed"
  reference_counts: Record<ReferenceStatus, number>
  changelog: DatasetChange[]
  created_at: string | null
}

interface CaseReference {
  id: string
  text: string
  status: ReferenceStatus
  origin: string
  provenance: string | null
  added_in_version: number
  approved_by_user_id: string | null
  approved_by_name: string | null
  approved_at: string | null
  source_result_id: string | null
}

interface BenchmarkCase {
  id: string
  external_id: string
  direction: Direction
  source_language: string
  target_language: string
  formality: Formality | null
  domain: string
  split: Split
  source_text: string
  instructions: string | null
  context: string | null
  code_context: string | null
  references: CaseReference[]
  metadata: CaseMetadata | null
  added_in_version: number
}

interface DatasetDetail {
  dataset: BenchmarkDataset
  cases: BenchmarkCase[]
  pagination: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

interface BenchmarkPipeline {
  id: string
  name: string
  description: string | null
  version: number
  stages: PipelineStage[]
  updated_at: string | null
}

interface OutcomeBlock {
  counts: Record<Verdict | "unjudged", number>
  acceptable_rate: number | null
  major_or_critical_rate: number | null
}

interface RunUsage {
  pipeline_prompt_tokens: number
  pipeline_completion_tokens: number
  judge_prompt_tokens: number
  judge_completion_tokens: number
  pipeline_cost: number | null
  judge_cost: number | null
  avg_pipeline_latency_ms: number | null
  avg_judge_latency_ms: number | null
}

interface RunSummary {
  total: number
  finished: number
  status_counts: Record<ResultStatus, number>
  execution_failures: number
  judge_failures: number
  reviewed: number
  auto: OutcomeBlock
  effective: OutcomeBlock
  by_direction: Record<string, { total: number; effective: OutcomeBlock }>
  usage: RunUsage
}

interface BenchmarkRun {
  id: string
  status: RunStatus
  split: Split
  direction: Direction | "all"
  max_cases: number
  case_count: number
  dataset: {
    id: string
    name: string
    version: number
    still_exists: boolean
    source_url?: string | null
    license?: string | null
    provenance?: string | null
  }
  pipeline: { id: string; name: string; version: number; stages: PipelineStage[] }
  judge: {
    provider: string
    model: string
    input_price_per_million: number | null
    output_price_per_million: number | null
    rubric_version: string
    rubric_hash: string
  }
  dataset_version: number
  case_fingerprint: string
  judge_fingerprint: string
  created_by: string | null
  created_at: string
  started_at: string | null
  finished_at: string | null
  summary: RunSummary
}

interface JudgeError {
  category: string
  severity: "minor" | "major" | "critical"
  span: string
  explanation: string
  source: "judge" | "deterministic"
}

interface ExtraTokenUsage {
  cache_read_input_tokens?: number | null
  cache_write_input_tokens?: number | null
  thought_tokens?: number | null
}

interface CallUsage extends ExtraTokenUsage {
  prompt_tokens: number | null
  completion_tokens: number | null
}

interface StageOutput extends ExtraTokenUsage {
  index: number
  role: StageRole
  provider: string
  model: string
  input: string | null
  output: string | null
  notes: string | null
  prompt_tokens: number | null
  completion_tokens: number | null
  latency_ms: number | null
  cost: number | null
  cost_unknown_reason?: string | null
  error: string | null
  in_flight?: boolean
}

interface HumanReview {
  id: string
  decision: Verdict
  preference_only: boolean
  notes: string | null
  reviewer_id: string | null
  reviewer_name: string | null
  created_at: string
  approved_reference: { reference_id: string; text: string; dataset_version: number } | null
}

interface CaseSnapshot {
  case_id: string | null
  external_id: string
  source_language: string
  target_language: string
  formality: Formality | null
  domain: string
  split: Split
  source_text: string
  instructions: string | null
  context: string | null
  code_context: string | null
  references: CaseReference[]
  metadata: CaseMetadata | null
}

interface BenchmarkResult {
  id: string
  position: number
  direction: Direction
  status: ResultStatus
  failure_stage: "execution" | "judge" | null
  error_message: string | null
  case: CaseSnapshot
  case_still_exists: boolean
  final_translation: string | null
  stages: StageOutput[]
  judge: {
    verdict: Verdict | null
    rationale: string | null
    errors: JudgeError[]
    error: string | null
    raw: unknown
    usage?: CallUsage | null
    cost_unknown_reason?: string | null
  }
  usage: {
    pipeline_prompt_tokens: number | null
    pipeline_completion_tokens: number | null
    pipeline_cost: number | null
    pipeline_latency_ms: number | null
    judge_prompt_tokens: number | null
    judge_completion_tokens: number | null
    judge_cost: number | null
    judge_latency_ms: number | null
  }
  human_verdict: Verdict | null
  human_reviews: HumanReview[]
  reviewed_at: string | null
  is_reviewed: boolean
  effective_verdict: Verdict | null
}

interface RunDetail {
  run: BenchmarkRun
  results: BenchmarkResult[]
}

interface RunComparison {
  runs: BenchmarkRun[]
  compatibility: {
    compatible: boolean
    reasons: string[]
    warnings: string[]
  }
}

interface ResultFilters {
  verdict: Verdict | "failed" | "pending" | "cancelled" | null
  direction: Direction | null
  unreviewed: boolean
}

export type {
  ApiEnvelope,
  BenchmarkCase,
  BenchmarkDataset,
  BenchmarkPipeline,
  BenchmarkResult,
  BenchmarkRun,
  BenchmarkSetup,
  CallUsage,
  CaseMetadata,
  CaseReference,
  CaseSnapshot,
  DatasetChange,
  DatasetDetail,
  Direction,
  ExtraTokenUsage,
  Formality,
  HumanReview,
  JudgeError,
  OutcomeBlock,
  PipelinePreset,
  PipelineStage,
  ProviderReadiness,
  ReferenceStatus,
  ResultFilters,
  ResultStatus,
  RunComparison,
  RunDetail,
  RunStatus,
  RunSummary,
  RunUsage,
  Split,
  StageOutput,
  StageRole,
  Verdict,
}
