import api from "../../../api"
import type { TeamAiModelListData, TeamAiProviderKeySettingsData } from "../../../types/generated"
import { awaitVaultOperation, checkSubmission, VaultError, verifyVault } from "../logic/aiKeyVault"
import type { KeyChange } from "../logic/aiKeyVault"
import { isVaultOrigin } from "../logic/vaultOrigin"

interface TeamAiProviderKeyResponse {
  data: TeamAiProviderKeySettingsData
  message: string | null
}

interface StoreAiProviderKeyPayload {
  provider: string
  api_key: string
}

const pin = import.meta.env.VITE_VAULT_PUBLIC_KEY
const inputOrigin = import.meta.env.VITE_VAULT_INPUT_ORIGIN

const fetchAiProviderKey = async (teamSlug: string, signal: AbortSignal): Promise<TeamAiProviderKeyResponse> => {
  const response = await api
    .get(`api/teams/${teamSlug}/ai-provider-key`, { signal, cache: "no-store" })
    .json<TeamAiProviderKeyResponse>()
  verifyVault(response.data, pin)
  if (pin && (!isVaultOrigin(inputOrigin) || inputOrigin === location.origin)) {
    throw new VaultError("The vault input needs a separate HTTPS origin. Contact your administrator.")
  }
  return response
}

/**
 * A redirect answer fails the request instead of being followed: a 307 or 308 would
 * make the browser send the body, and the key in it, to whatever URL the answer names.
 */
const storeAiProviderKey = async (
  teamSlug: string,
  payload: StoreAiProviderKeyPayload,
  change: KeyChange,
): Promise<TeamAiProviderKeyResponse> => {
  checkSubmission(change.settings, pin, payload)
  const response = await api
    .put(`api/teams/${teamSlug}/ai-provider-key`, {
      json: payload,
      redirect: "error",
      retry: 0,
      signal: change.signal,
    })
    .json<TeamAiProviderKeyResponse>()
  return awaitVaultOperation(change, response, (deadline) => fetchAiProviderKey(teamSlug, deadline))
}

const removeAiProviderKey = async (teamSlug: string, change: KeyChange): Promise<TeamAiProviderKeyResponse> => {
  verifyVault(change.settings, pin)
  const response = await api
    .delete(`api/teams/${teamSlug}/ai-provider-key`, { signal: change.signal, retry: 0, redirect: "error" })
    .json<TeamAiProviderKeyResponse>()
  return awaitVaultOperation(change, response, (deadline) => fetchAiProviderKey(teamSlug, deadline))
}

const fetchAiModels = (teamSlug: string, signal: AbortSignal): Promise<TeamAiModelListData> =>
  api.get(`api/teams/${teamSlug}/ai-provider-key/models`, { signal, cache: "no-store" }).json<TeamAiModelListData>()

const updateAiModel = async (
  teamSlug: string,
  model: string | null,
  signal: AbortSignal,
): Promise<TeamAiProviderKeyResponse> => {
  const response = await api
    .put(`api/teams/${teamSlug}/ai-provider-key/model`, { json: { model }, signal })
    .json<TeamAiProviderKeyResponse>()
  verifyVault(response.data, pin)
  return response
}

export type { StoreAiProviderKeyPayload, TeamAiProviderKeyResponse }
export { fetchAiModels, fetchAiProviderKey, removeAiProviderKey, storeAiProviderKey, updateAiModel }
