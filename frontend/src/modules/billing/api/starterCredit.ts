import api from "../../../api"
import type { StarterCreditStatusData } from "../../../types/generated"

const fetchStarterCredit = async (): Promise<StarterCreditStatusData> =>
  api.get("api/user/starter-credit").json<StarterCreditStatusData>()

const sendVerificationEmail = async (): Promise<void> => {
  await api.post("email/verification-notification")
}

export { fetchStarterCredit, sendVerificationEmail }
