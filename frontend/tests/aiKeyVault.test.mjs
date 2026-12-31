import { awaitVaultOperation, checkSubmission, prepareKey, VaultError } from "../src/modules/teams/logic/aiKeyVault.ts"
import { isVaultOrigin, trustedMessage } from "../src/modules/teams/logic/vaultOrigin.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

const payload = { provider: "openai", api_key: "x".repeat(512) }
const settings = { vault_team_id: "123", vault_public_key: "pinned" }

const generateVault = async (modulusLength) => {
  const { publicKey, privateKey } = await crypto.subtle.generateKey(
    { name: "RSA-OAEP", hash: "SHA-256", modulusLength, publicExponent: new Uint8Array([1, 0, 1]) },
    true,
    ["encrypt", "decrypt"],
  )
  const pin = Buffer.from(await crypto.subtle.exportKey("spki", publicKey)).toString("base64")
  return { pin, privateKey }
}

void test("the vault can decrypt compact JWE and authenticate the protected header", async () => {
  const { pin, privateKey } = await generateVault(3072)
  const start = Math.floor(Date.now() / 1000)
  const encrypted = await prepareKey({ ...settings, vault_public_key: pin }, pin, payload)
  checkSubmission({ ...settings, vault_public_key: pin }, pin, encrypted)
  assert.equal(encrypted.provider, payload.provider)
  assert.ok(!JSON.stringify(encrypted).includes(payload.api_key))
  const parts = encrypted.api_key.split(".")
  assert.equal(parts.length, 5)
  assert.ok(parts.every((part) => /^[\w-]+$/u.test(part)))
  const [header, wrapped, iv, ciphertext, tag] = parts.map((part) => Buffer.from(part, "base64url"))
  assert.deepEqual(JSON.parse(header.toString()), { alg: "RSA-OAEP-256", enc: "A256GCM" })
  assert.equal(iv.length, 12)
  assert.equal(tag.length, 16)
  const raw = await crypto.subtle.decrypt("RSA-OAEP", privateKey, wrapped)
  assert.equal(raw.byteLength, 32)
  const key = await crypto.subtle.importKey("raw", raw, "AES-GCM", false, ["decrypt"])
  const decrypt = (aad) =>
    crypto.subtle.decrypt(
      { name: "AES-GCM", iv, additionalData: Buffer.from(aad) },
      key,
      Buffer.concat([ciphertext, tag]),
    )
  await assert.rejects(decrypt("changed"))
  const { expires_at, nonce, ...data } = JSON.parse(new TextDecoder().decode(await decrypt(parts[0])))
  assert.deepEqual(data, { ...payload, team_id: settings.vault_team_id })
  assert.match(nonce, /^[\da-f]{8}-[\da-f]{4}-4[\da-f]{3}-[89ab][\da-f]{3}-[\da-f]{12}$/u)
  assert.ok(
    Number.isInteger(expires_at) && expires_at >= start + 120 && expires_at <= Math.floor(Date.now() / 1000) + 120,
  )
})

void test("plaintext requires both an unpinned build and explicit legacy settings", async () => {
  const legacy = { vault_public_key: null }
  checkSubmission(legacy, undefined, payload)
  assert.throws(() => checkSubmission(settings, "pinned", payload), VaultError)
  assert.throws(() => checkSubmission(settings, "pinned", { ...payload, api_key: "a.b.c.d.e" }), VaultError)
  await assert.rejects(prepareKey(legacy, undefined, payload), VaultError)
  await assert.rejects(prepareKey(legacy, "pinned", payload), VaultError)
  await assert.rejects(prepareKey({}, undefined, payload), VaultError)
  await assert.rejects(prepareKey(settings, undefined, payload), VaultError)
  await assert.rejects(prepareKey(settings, "another", payload), VaultError)
  await assert.rejects(prepareKey(settings, "pinned", payload))
  const { pin } = await generateVault(2048)
  await assert.rejects(prepareKey({ ...settings, vault_public_key: pin }, pin, payload), /too short/u)
})

void test("vault messaging requires an exact HTTPS origin and the expected window", () => {
  const origin = "https://input.example:8443"
  const source = {}
  assert.ok(trustedMessage({ source, origin }, source, origin))
  assert.ok(!trustedMessage({ source: {}, origin }, source, origin))
  assert.ok(!trustedMessage({ source: null, origin }, null, origin))
  assert.ok(!trustedMessage({ source, origin: "https://input.example" }, source, origin))
  for (const invalid of [
    undefined,
    "*",
    "null",
    "http://input.example",
    "https://*.example",
    `${origin}/path`,
    "https://x@input.example",
  ]) {
    assert.ok(!isVaultOrigin(invalid))
    assert.ok(!trustedMessage({ source, origin: invalid }, source, invalid))
  }
})

void test("the standalone input clears its field and posts only ciphertext or a safe error to the parent", async (context) => {
  const { build } = await import("vite")
  const { pin } = await generateVault(3072)
  const origin = "https://parent.example"
  const previousEnv = process.env
  process.env = { ...previousEnv, VITE_VAULT_PUBLIC_KEY: pin, VITE_VAULT_PARENT_ORIGIN: origin }
  context.after(() => {
    process.env = previousEnv
  })
  const bundle = await build({
    configFile: "vite.vault.config.ts",
    logLevel: "error",
    build: { write: false },
  })
  const nginx = bundle.output.find((file) => file.fileName === "vault-headers.conf")
  assert.ok(
    nginx.source.includes(
      `add_header Content-Security-Policy "default-src 'none'; script-src 'self'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors ${origin}" always;`,
    ),
  )
  assert.ok(!bundle.output.some((file) => file.fileName === "index.html"))
  const chunks = bundle.output.filter((file) => file.type === "chunk")
  assert.equal(chunks.length, 1)
  assert.ok(!Object.keys(chunks[0].modules).some((path) => path.includes("node_modules")))
  const sent = []
  const source = {
    postMessage: (message, target) => {
      assert.equal(target, origin)
      sent.push(message)
    },
  }
  const input = { disabled: true, value: "", addEventListener: context.mock.fn() }
  let receive
  globalThis.window = {
    parent: source,
    addEventListener: (name, listener) => {
      assert.equal(name, "message")
      receive = listener
    },
  }
  globalThis.location = { origin: "https://input.example" }
  globalThis.document = { querySelector: () => input }
  context.after(() => {
    delete globalThis.window
    delete globalThis.location
    delete globalThis.document
  })
  await import(`data:text/javascript;base64,${Buffer.from(chunks[0].code).toString("base64")}`)
  const init = { type: "vault-init", teamId: "123", pin }
  await receive({ source: {}, origin, data: init })
  await receive({ source, origin: "https://other.example", data: init })
  assert.deepEqual(sent, [])
  await receive({ source, origin, data: { ...init, pin: "different" } })
  assert.equal(input.disabled, true)
  assert.deepEqual(sent.pop(), { type: "vault-unavailable" })
  await receive({ source, origin, data: init })
  assert.deepEqual(sent.pop(), { type: "vault-ready" })
  const data = { type: "vault-encrypt", id: "request", provider: "openai" }
  input.value = "invalid"
  await receive({ source, origin, data })
  assert.equal(input.value, "")
  assert.equal(sent[0].type, "vault-error")
  input.value = payload.api_key
  await receive({ source, origin, data })
  assert.equal(input.value, "")
  assert.equal(sent.length, 2)
  assert.equal(sent[1].type, "vault-result")
  assert.equal(sent[1].id, data.id)
  checkSubmission({ ...settings, vault_public_key: pin }, pin, { api_key: sent[1].ciphertext })
  assert.ok(!JSON.stringify(sent).includes(payload.api_key))
})

const response = (status, overrides = {}) => ({
  data: { ...settings, vault_operation: { id: "change", status }, ...overrides },
  message: payload.api_key,
})

void test("polling only accepts the original vault, team and operation and ignores server messages", async ({
  signal,
}) => {
  const poll = (result) => awaitVaultOperation({ settings, signal }, response("pending"), () => Promise.resolve(result))
  const success = response("succeeded")
  const failures = [
    assert.rejects(poll(response("rejected")), /provider rejected/u),
    assert.rejects(poll(response("failed")), /could not be updated/u),
    assert.rejects(poll(response("forbidden")), /permission/u),
    assert.rejects(poll(response("succeeded", { vault_operation: null })), /settings changed/u),
    assert.rejects(
      poll(response("succeeded", { vault_operation: { id: "other", status: "succeeded" } })),
      /settings changed/u,
    ),
    assert.rejects(poll(response("succeeded", { vault_team_id: "other" })), /settings changed/u),
    assert.rejects(poll(response("succeeded", { vault_public_key: null })), /settings changed/u),
  ]
  const [confirmed] = await Promise.all([poll(success), ...failures])
  assert.deepEqual(confirmed, { data: success.data, message: null })
})

void test("legacy and cancelled requests never poll", async ({ signal }) => {
  const legacy = { settings: { vault_public_key: null }, signal }
  const result = { data: legacy.settings, message: "Saved" }
  assert.equal(await awaitVaultOperation(legacy, result, assert.fail), result)
  await assert.rejects(
    awaitVaultOperation({ settings, signal: AbortSignal.abort() }, response("pending"), assert.fail),
    /could not be confirmed/u,
  )
})
