import { prepareKey } from "../logic/aiKeyVault"
import { keyInputProblem } from "../logic/aiProviderKey"
import { isVaultOrigin, trustedMessage } from "../logic/vaultOrigin"

const parentOrigin = import.meta.env.VITE_VAULT_PARENT_ORIGIN
const pin = import.meta.env.VITE_VAULT_PUBLIC_KEY
const input = document.querySelector<HTMLInputElement>("#ai-key-value")!
let teamId: string | undefined

if (!pin || !isVaultOrigin(parentOrigin) || parentOrigin === location.origin || Object.is(window.parent, globalThis)) {
  throw new Error("Invalid vault input configuration.")
}

const send = (message: object): void => window.parent.postMessage(message, parentOrigin)

input.addEventListener("keydown", (event) => {
  if (event.key === "Enter" && !event.isComposing) {
    send({ type: "vault-submit" })
  }
})

window.addEventListener("message", async (event) => {
  if (!trustedMessage(event, window.parent, parentOrigin)) {
    return
  }
  const message = event.data
  if (message?.type === "vault-init" && !teamId) {
    if (message.pin !== pin || typeof message.teamId !== "string" || !message.teamId) {
      send({ type: "vault-unavailable" })
      return
    }
    ;({ teamId } = message)
    input.disabled = false
    send({ type: "vault-ready" })
    return
  }
  if (!teamId || message?.type !== "vault-encrypt" || input.disabled) {
    return
  }
  const { id, provider } = message
  if (typeof id !== "string" || typeof provider !== "string" || !provider) {
    return
  }
  const value = input.value.trim()
  input.value = ""
  const problem = keyInputProblem(value)
  if (problem) {
    send({ type: "vault-error", id, problem })
    return
  }
  input.disabled = true
  try {
    const encrypted = await prepareKey({ vault_public_key: pin, vault_team_id: teamId }, pin, {
      provider,
      api_key: value,
    })
    send({ type: "vault-result", id, ciphertext: encrypted.api_key })
  } catch {
    send({ type: "vault-error", id })
  } finally {
    input.disabled = false
  }
})
