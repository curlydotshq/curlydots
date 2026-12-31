import {
  blockerMessages,
  formBlocker,
  keyInputProblem,
  keyStatus,
  maskedKey,
  requestForTeam,
  submissionError,
} from "../src/modules/teams/logic/aiProviderKey.ts"
import assert from "node:assert/strict"
// oxlint-disable-next-line import/no-nodejs-modules -- The redirect test answers on loopback from the Node test runner.
import { createServer as createHttpServer } from "node:http"
import { test } from "node:test"

const settings = (overrides = {}) => ({
  available: true,
  can_manage: true,
  entitled: true,
  encrypted_connection: true,
  post_quantum_connection: null,
  post_quantum_connection_required: false,
  ...overrides,
})

void test("the form is offered only to an owner on an installation that can store keys", () => {
  assert.equal(formBlocker(settings()), null)
  assert.equal(formBlocker(settings({ available: false })), "unavailable")
  assert.equal(formBlocker(settings({ can_manage: false })), "not-owner")
  assert.equal(formBlocker(settings({ available: false, can_manage: false })), "unavailable")
})

void test("when post-quantum connections are required, the form is withheld unless this connection is one", () => {
  const required = { post_quantum_connection_required: true }
  assert.equal(formBlocker(settings({ ...required, post_quantum_connection: true })), null)
  assert.equal(formBlocker(settings({ ...required, post_quantum_connection: false })), "classical-connection")
  assert.equal(formBlocker(settings({ ...required, post_quantum_connection: null })), "classical-connection")
  assert.equal(formBlocker(settings({ post_quantum_connection: false })), null)
  for (const message of Object.values(blockerMessages)) {
    assert.ok(message.length > 20)
  }
})

void test("the form is withheld on a connection the server did not see as HTTPS, before a key is typed", () => {
  assert.equal(formBlocker(settings({ encrypted_connection: false })), "unencrypted-connection")
  assert.equal(formBlocker(settings({ encrypted_connection: false, entitled: false })), "plan-required")
  assert.equal(
    formBlocker(
      settings({ encrypted_connection: false, post_quantum_connection_required: true, post_quantum_connection: true }),
    ),
    "unencrypted-connection",
  )
  assert.match(blockerMessages["unencrypted-connection"], /not encrypted/u)
})

void test("a stored key is shown as dots and its last characters only", () => {
  assert.equal(maskedKey("k5l6"), "••••••••k5l6")
  assert.equal(maskedKey(""), "••••••••")
})

void test("status distinguishes a working key from one the provider rejected", () => {
  assert.deepEqual(keyStatus({ status: "active" }, true), { label: "Active", severity: "success" })
  assert.deepEqual(keyStatus({ status: "rejected" }, true), { label: "Rejected by provider", severity: "danger" })
})

void test("a team whose plan does not include its own key cannot add one, and a stored key shows as not in use", () => {
  assert.equal(formBlocker(settings({ entitled: false })), "plan-required")
  assert.equal(formBlocker(settings({ entitled: false, can_manage: false })), "not-owner")
  assert.equal(formBlocker(settings({ entitled: false, available: false })), "unavailable")
  assert.equal(
    formBlocker(settings({ entitled: false, post_quantum_connection_required: true, post_quantum_connection: false })),
    "plan-required",
  )
  assert.match(blockerMessages["plan-required"], /plan does not include/u)
  assert.deepEqual(keyStatus({ status: "active" }, false), { label: "Not in use", severity: "warn" })
  assert.deepEqual(keyStatus({ status: "rejected" }, false), { label: "Rejected by provider", severity: "danger" })
})

void test("key input follows the server's rule and tolerates whitespace around a pasted key", () => {
  const key = "sk-proj-abcdefghijklmnopqrstuvwxyz"
  assert.equal(keyInputProblem(key), null)
  assert.equal(keyInputProblem(`  ${key}\n`), null)
  assert.equal(keyInputProblem(""), "Paste the API key.")
  assert.equal(keyInputProblem("   "), "Paste the API key.")
  assert.equal(keyInputProblem("sk-short"), "This does not look like a complete API key.")
  assert.equal(keyInputProblem("a".repeat(19)), "This does not look like a complete API key.")
  assert.equal(keyInputProblem("a".repeat(20)), null)
  assert.equal(keyInputProblem("a".repeat(512)), null)
  assert.equal(keyInputProblem("a".repeat(513)), "This does not look like a complete API key.")
  assert.equal(keyInputProblem("sk-proj-abc def-ghijklmnopqrstuvw"), "The API key must not contain spaces or line breaks.")
  assert.equal(keyInputProblem("sk-proj-abc\ndef-ghijklmnopqrstuvw"), "The API key must not contain spaces or line breaks.")
  assert.equal(keyInputProblem("sk-proj-äbcdefghijklmnopqrstuvwxyz"), "The API key must not contain spaces or line breaks.")
})

void test("a failed save shows the server's reason and never the submitted key", () => {
  assert.equal(
    submissionError(422, { message: "The given data was invalid.", errors: { api_key: ["OpenAI does not accept this key."] } }),
    "OpenAI does not accept this key.",
  )
  assert.equal(submissionError(429, { message: "Too Many Attempts." }), "Too many attempts. Wait a minute, then try again.")
  assert.equal(submissionError(503, { message: "OpenAI could not be reached." }), "OpenAI could not be reached.")
  assert.equal(submissionError(403, { message: "Not stored." }), "Not stored.")
  assert.equal(submissionError(500, undefined), "The key could not be saved. Try again.")
  assert.equal(submissionError(undefined, undefined), "The key could not be saved. Try again.")
})

const deferred = () => Promise.withResolvers()

void test("a save or removal is sent for the team shown when it started and applied only while that team is still shown", async () => {
  const displayed = "acme"
  const requestedFor = []
  const answer = deferred()

  const pending = requestForTeam(
    () => displayed,
    (team) => {
      requestedFor.push(team)
      return answer.promise
    },
  )
  answer.resolve({ data: "acme's key" })

  assert.deepEqual(await pending, { stale: false, value: { data: "acme's key" } })
  assert.deepEqual(requestedFor, ["acme"])
})

void test("an answer that arrives after switching teams is dropped, so one team's key is never shown as another's", async () => {
  let displayed = "acme"
  const requestedFor = []
  const answer = deferred()

  const pending = requestForTeam(
    () => displayed,
    (team) => {
      requestedFor.push(team)
      return answer.promise
    },
  )
  displayed = "globex"
  answer.resolve({ data: "acme's key" })

  assert.deepEqual(await pending, { stale: true })
  assert.deepEqual(requestedFor, ["acme"])
})

void test("a failure that arrives after switching teams is dropped too, and one that arrives in time is reported", async () => {
  let displayed = "acme"
  const late = deferred()
  const pendingLate = requestForTeam(
    () => displayed,
    () => late.promise,
  )
  displayed = "globex"
  late.reject(new Error("acme's key was rejected"))
  assert.deepEqual(await pendingLate, { stale: true })

  const failure = new Error("globex's key was rejected")
  const inTime = await requestForTeam(
    () => displayed,
    () => Promise.reject(failure),
  )
  assert.equal(inTime.stale, false)
  assert.equal(inTime.error, failure)
})

const listen = async (context, handler) => {
  const server = createHttpServer(handler)
  const listening = Promise.withResolvers()
  server.listen(0, "127.0.0.1", listening.resolve)
  await listening.promise
  context.after(() => {
    server.closeAllConnections()
    server.close()
  })
  return `http://127.0.0.1:${server.address().port}`
}

const bodyOf = async (request) => {
  let body = ""
  for await (const chunk of request) {
    body += chunk
  }
  return body
}

void test("a redirect answer to storing a key fails the request, and the key is not sent on to where the redirect points", async (context) => {
  const payload = { provider: "openai", api_key: `sk-proj-${"r".repeat(48)}` }

  const elsewhere = []
  const elsewhereUrl = await listen(context, async (request, response) => {
    elsewhere.push({ method: request.method, body: await bodyOf(request) })
    response.writeHead(200, { "Content-Type": "application/json" }).end("{}")
  })
  const app = []
  const appUrl = await listen(context, async (request, response) => {
    app.push({ method: request.method, url: request.url, body: await bodyOf(request) })
    response.writeHead(request.url.includes("permanent") ? 308 : 307, { Location: `${elsewhereUrl}/collect` }).end()
  })

  const { createServer } = await import("vite")
  const vite = await createServer({
    configFile: false,
    define: {
      "import.meta.env.VITE_API_BASE_URL": JSON.stringify(appUrl),
      "import.meta.env.VITE_VAULT_PUBLIC_KEY": '""',
    },
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
  })
  context.after(() => vite.close())
  globalThis.document = { cookie: "" }
  context.after(() => {
    delete globalThis.document
  })
  const { default: api } = await vite.ssrLoadModule("/src/api.ts")
  const { storeAiProviderKey } = await vite.ssrLoadModule("/src/modules/teams/api/aiProviderKey.ts")

  const legacy = { settings: { vault_public_key: null }, signal: context.signal }
  await assert.rejects(storeAiProviderKey("temporary", payload, legacy))
  await assert.rejects(storeAiProviderKey("permanent", payload, legacy))
  assert.deepEqual(
    new Set(app.map((request) => `${request.method} ${request.url}`)),
    new Set(["PUT /api/teams/temporary/ai-provider-key", "PUT /api/teams/permanent/ai-provider-key"]),
  )
  assert.ok(app.every((request) => request.body === JSON.stringify(payload)))
  assert.deepEqual(elsewhere, [])

  // The same request without the refusal is followed, key included: this is what the assertion above rules out.
  await api.put("api/teams/temporary/ai-provider-key", { json: payload }).json()
  assert.deepEqual(elsewhere, [{ method: "PUT", body: JSON.stringify(payload) }])
})
