import api from "../../../api"
import type { AiUsageFilters, AiUsageReport } from "../types"

const fetchAiUsageReport = async ({ from, to, feature }: AiUsageFilters): Promise<AiUsageReport> =>
    api
        .get("api/admin/ai-usage", {
            searchParams: feature ? { from, to, feature } : { from, to },
        })
        .json<AiUsageReport>()

export default fetchAiUsageReport
