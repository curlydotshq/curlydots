import type { StoreAiProviderKeyPayload, TeamAiProviderKeyResponse } from "../api/aiProviderKey"

type Settings = TeamAiProviderKeyResponse["data"]
type VaultIdentity = Pick<Settings, "vault_public_key" | "vault_team_id">

interface KeyChange {
  settings: Settings
  signal: AbortSignal
}

class VaultError extends Error {
  override name = "VaultError"
}

const verifyVault = (settings: VaultIdentity, pin: string | undefined): void => {
  if (!pin && settings.vault_public_key === null) {
    return
  }
  if (
    !pin ||
    pin !== settings.vault_public_key ||
    typeof settings.vault_team_id !== "string" ||
    !settings.vault_team_id
  ) {
    throw new VaultError("The key vault configuration does not match this app. Contact your administrator.")
  }
}

const base64Url = (bytes: Uint8Array): string =>
  btoa(String.fromCharCode(...bytes))
    .replaceAll("+", "-")
    .replaceAll("/", "_")
    .replace(/=+$/u, "")

const protectedHeader = base64Url(new TextEncoder().encode(JSON.stringify({ alg: "RSA-OAEP-256", enc: "A256GCM" })))

const prepareKey = async (
  settings: VaultIdentity,
  pin: string | undefined,
  payload: StoreAiProviderKeyPayload,
): Promise<StoreAiProviderKeyPayload> => {
  verifyVault(settings, pin)
  if (!pin) {
    throw new VaultError("The vault encryption key is missing.")
  }

  const publicKey = await crypto.subtle.importKey(
    "spki",
    Uint8Array.from(atob(pin), (character) => character.charCodeAt(0)),
    { name: "RSA-OAEP", hash: "SHA-256" },
    false,
    ["wrapKey"],
  )
  if ((publicKey.algorithm as RsaHashedKeyAlgorithm).modulusLength < 3072) {
    throw new VaultError("The vault encryption key is too short. Contact your administrator.")
  }

  const encoder = new TextEncoder()
  const key = await crypto.subtle.generateKey({ name: "AES-GCM", length: 256 }, true, ["encrypt"])
  const wrapped = await crypto.subtle.wrapKey("raw", key, publicKey, "RSA-OAEP")
  const iv = crypto.getRandomValues(new Uint8Array(12))
  const plaintext = JSON.stringify({
    team_id: settings.vault_team_id,
    provider: payload.provider,
    api_key: payload.api_key,
    expires_at: Math.floor(Date.now() / 1000) + 120,
    nonce: crypto.randomUUID(),
  })
  const encrypted = new Uint8Array(
    await crypto.subtle.encrypt(
      { name: "AES-GCM", iv, additionalData: encoder.encode(protectedHeader), tagLength: 128 },
      key,
      encoder.encode(plaintext),
    ),
  )

  // WebCrypto appends the tag to the ciphertext; compact JWE needs a separate segment.
  return {
    provider: payload.provider,
    api_key: [
      protectedHeader,
      base64Url(new Uint8Array(wrapped)),
      base64Url(iv),
      base64Url(encrypted.subarray(0, -16)),
      base64Url(encrypted.subarray(-16)),
    ].join("."),
  }
}

const checkSubmission = (
  settings: VaultIdentity,
  pin: string | undefined,
  payload: StoreAiProviderKeyPayload,
): void => {
  verifyVault(settings, pin)
  if (pin && !isEncryptedKey(payload.api_key)) {
    throw new VaultError("The key could not be encrypted. Reload the page and try again.")
  }
}

const isEncryptedKey = (value: unknown): value is string => {
  if (typeof value !== "string") {
    return false
  }
  const parts = value.split(".")
  return (
    parts.length === 5 &&
    parts[0] === protectedHeader &&
    parts[1].length >= 512 &&
    parts[2].length === 16 &&
    parts[4].length === 22 &&
    parts.every((part) => /^[\w-]+$/u.test(part))
  )
}

const awaitVaultOperation = async (
  { settings, signal }: KeyChange,
  response: TeamAiProviderKeyResponse,
  fetchSettings: (signal: AbortSignal) => Promise<TeamAiProviderKeyResponse>,
): Promise<TeamAiProviderKeyResponse> => {
  if (settings.vault_public_key === null) {
    return response
  }
  const operationId = response.data.vault_operation?.id
  const deadline = AbortSignal.any([signal, AbortSignal.timeout(60_000)])
  const poll = async (current: TeamAiProviderKeyResponse): Promise<TeamAiProviderKeyResponse> => {
    deadline.throwIfAborted()
    const { vault_operation: operation, vault_public_key, vault_team_id } = current.data
    if (
      typeof operationId !== "string" ||
      !operationId ||
      operation?.id !== operationId ||
      vault_public_key !== settings.vault_public_key ||
      vault_team_id !== settings.vault_team_id
    ) {
      throw new VaultError("The key settings changed. Reload the page to check the current key.")
    }
    switch (operation.status) {
      case "succeeded": {
        return { data: current.data, message: null }
      }
      case "rejected": {
        throw new VaultError("The provider rejected this key. Check the key and try again.")
      }
      case "forbidden": {
        throw new VaultError("You do not have permission to change this key.")
      }
      case "pending": {
        // oxlint-disable-next-line promise/avoid-new -- Browser timers do not return promises.
        await new Promise<void>((resolve) => setTimeout(resolve, 1000))
        deadline.throwIfAborted()
        return poll(await fetchSettings(deadline))
      }
      default: {
        throw new VaultError("The key could not be updated. Try again.")
      }
    }
  }
  try {
    return await poll(response)
  } catch (error) {
    if (error instanceof VaultError) {
      throw error
    }
    throw new VaultError("The key update could not be confirmed. Reload the page to check its status.")
  }
}

export type { KeyChange }
export { awaitVaultOperation, checkSubmission, isEncryptedKey, prepareKey, VaultError, verifyVault }
