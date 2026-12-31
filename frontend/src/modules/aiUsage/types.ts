/**
 * Money values are USD micros (1 USD = 1,000,000). List price and batch counts only
 * cover requests made with the platform's provider key.
 */
interface UsageMetrics {
    requests: number
    failed_requests: number
    platform_requests: number
    batch_requests: number
    team_key_requests: number
    input_tokens: number
    cached_input_tokens: number
    output_tokens: number
    list_price_usd_micros: number
    batch_list_price_usd_micros: number
    batch_savings_usd_micros: number
    provider_cost_usd_micros: number
    billed_usd_micros: number
    margin_usd_micros: number
    team_key_list_price_usd_micros: number
}

interface DailyUsage extends UsageMetrics {
    date: string
}

interface ProjectUsage extends UsageMetrics {
    project_id: number | null
    project_name: string | null
}

interface TeamUsage extends UsageMetrics {
    team_id: number | null
    team_name: string | null
    team_slug: string | null
    projects: ProjectUsage[]
}

interface ModelUsage extends UsageMetrics {
    provider: string
    model: string
}

interface FailureGroup {
    provider: string
    model: string
    error_code: string | null
    requests: number
    last_failed_at: string
}

type UsageFeature = "translation" | "translation_repair" | "translation_questions" | "translation_qa" | "glossary" | "benchmark"

interface AiUsageReport {
    from: string
    to: string
    markup_percent: number
    openai_reconciliation: {
        days: number
        through: string
        reported_usd_micros: number
        estimated_usd_micros: number
        difference_usd_micros: number
        margin_usd_micros: number
    } | null
    totals: UsageMetrics
    daily: DailyUsage[]
    teams: TeamUsage[]
    models: ModelUsage[]
    failures: FailureGroup[]
}

interface AiUsageFilters {
    from: string
    to: string
    feature: UsageFeature | null
}

export type {
    AiUsageFilters,
    AiUsageReport,
    DailyUsage,
    FailureGroup,
    ModelUsage,
    ProjectUsage,
    TeamUsage,
    UsageFeature,
    UsageMetrics,
}
