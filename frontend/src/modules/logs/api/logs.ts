import api from "../../../api"
import type { TeamGithubWebhookLogsResponseData, TeamTranslationSyncRunsResponseData } from "../../../types/generated"

interface GithubWebhookLogFilters {
  project?: string
  receipt_status?: string
  cli_sync_status?: string
  event?: string
}

interface GithubWebhookLogQuery extends GithubWebhookLogFilters {
  page?: number
}

interface TranslationSyncRunLogFilters {
  project?: string
  status?: string
  pull_request_status?: string
}

interface TranslationSyncRunLogQuery extends TranslationSyncRunLogFilters {
  page?: number
}

const cleanParams = (params: Record<string, string | number | undefined>): Record<string, string | number> =>
  Object.fromEntries(
    Object.entries(params).filter(
      (entry): entry is [string, string | number] => entry[1] !== undefined && entry[1] !== "",
    ),
  )

const fetchGithubWebhookLogs = async (
  teamSlug: string,
  query: GithubWebhookLogQuery = {},
): Promise<TeamGithubWebhookLogsResponseData> =>
  api
    .get(`api/teams/${teamSlug}/logs/github-webhooks`, {
      searchParams: cleanParams({ ...query }),
    })
    .json<TeamGithubWebhookLogsResponseData>()

const fetchTranslationSyncRunLogs = async (
  teamSlug: string,
  query: TranslationSyncRunLogQuery = {},
): Promise<TeamTranslationSyncRunsResponseData> =>
  api
    .get(`api/teams/${teamSlug}/logs/translation-sync-runs`, {
      searchParams: cleanParams({ ...query }),
    })
    .json<TeamTranslationSyncRunsResponseData>()

export type { GithubWebhookLogFilters, GithubWebhookLogQuery, TranslationSyncRunLogFilters, TranslationSyncRunLogQuery }
export { fetchGithubWebhookLogs, fetchTranslationSyncRunLogs }
