import api from "../../../api"
import type { TeamAiUsageData } from "../../../types/generated"

/** Narrows the listed requests; the totals always cover the whole month. */
interface UsageFilters {
  status?: string
  project?: string
}

interface UsageQuery extends UsageFilters {
  month?: string
  page?: number
}

const fetchUsage = async (teamSlug: string, query: UsageQuery = {}): Promise<TeamAiUsageData> =>
  api.get(`api/teams/${teamSlug}/usage`, { searchParams: { ...query } }).json<TeamAiUsageData>()

export type { UsageFilters }
export default fetchUsage
