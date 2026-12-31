import api from "../../../api"
import type { SocialProvider } from "../../auth/logic/socialLogin"

const isPasswordConfirmed = async (): Promise<boolean> => {
  const { confirmed } = await api.get("user/confirmed-password-status").json<{ confirmed: boolean }>()
  return confirmed
}

const confirmPassword = async (password: string): Promise<void> => {
  await api.post("user/confirm-password", { json: { password } })
}

const enableTwoFactor = async (): Promise<void> => {
  await api.post("user/two-factor-authentication")
}

const fetchTwoFactorSetup = async (): Promise<{ svg: string; secretKey: string }> => {
  const [{ svg }, { secretKey }] = await Promise.all([
    api.get("user/two-factor-qr-code").json<{ svg: string }>(),
    api.get("user/two-factor-secret-key").json<{ secretKey: string }>(),
  ])
  return { svg, secretKey }
}

const confirmTwoFactor = async (code: string): Promise<void> => {
  await api.post("user/confirmed-two-factor-authentication", { json: { code } })
}

/**
 * Drop a setup that was never confirmed, so the next one starts with a new key.
 */
const discardTwoFactorSetup = async (): Promise<void> => {
  await api.delete("api/user/two-factor-setup")
}

const disableTwoFactor = async (): Promise<void> => {
  await api.delete("user/two-factor-authentication")
}

const fetchRecoveryCodes = async (): Promise<string[]> => api.get("user/two-factor-recovery-codes").json<string[]>()

const regenerateRecoveryCodes = async (): Promise<void> => {
  await api.post("user/two-factor-recovery-codes")
}

const fetchConnectedAccounts = async (): Promise<SocialProvider[]> => {
  const { providers } = await api.get("api/user/connected-accounts").json<{ providers: SocialProvider[] }>()
  return providers
}

/**
 * Resolves to the provider page where the user approves the connection.
 */
const startConnectingAccount = async (provider: SocialProvider): Promise<string> => {
  const { url } = await api.post(`api/user/connected-accounts/${provider}`).json<{ url: string }>()
  return url
}

const disconnectAccount = async (provider: SocialProvider): Promise<void> => {
  await api.delete(`api/user/connected-accounts/${provider}`)
}

const sendPasswordSetupLink = async (): Promise<void> => {
  await api.post("api/user/password-setup-link")
}

export {
  confirmPassword,
  confirmTwoFactor,
  disableTwoFactor,
  discardTwoFactorSetup,
  disconnectAccount,
  enableTwoFactor,
  fetchConnectedAccounts,
  fetchRecoveryCodes,
  fetchTwoFactorSetup,
  isPasswordConfirmed,
  regenerateRecoveryCodes,
  sendPasswordSetupLink,
  startConnectingAccount,
}
