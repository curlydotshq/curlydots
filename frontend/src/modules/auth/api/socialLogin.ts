import api from "../../../api"
import type { SocialProvider } from "../logic/socialLogin"

interface SocialLoginState {
  providers: SocialProvider[]
  pending_provider: SocialProvider | null
  pending_email: string | null
}

const fetchSocialLoginState = async (): Promise<SocialLoginState> => api.get("api/auth/social").json<SocialLoginState>()

export type { SocialLoginState }
export { fetchSocialLoginState }
