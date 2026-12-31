import api from "../../../api"
import type { DashboardResponse } from "../types"

const fetchDashboard = async (): Promise<DashboardResponse> => api.get("api/dashboard").json<DashboardResponse>()

export default fetchDashboard
