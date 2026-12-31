import { awaitModels, DEFAULT_MODEL, modelOptions } from "../src/modules/teams/logic/aiModels.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

const luna = { id: "gpt-6-luna", label: "gpt-6-luna", has_price: true }
const answers = (...lists) => {
  const calls = { count: 0 }
  const next = () => {
    const list = lists[Math.min(calls.count, lists.length - 1)]
    calls.count += 1
    return Promise.resolve(list)
  }
  return { calls, next }
}
const polling = { interval: 0, attempts: 5 }
const pending = { status: "pending", models: [] }

void test("the list is asked for until a worker has the provider's answer", async () => {
  const { calls, next } = answers(pending, pending, { status: "ready", models: [luna] })
  assert.deepEqual(await awaitModels(next, new AbortController().signal, polling), [luna])
  assert.equal(calls.count, 3)
})

void test("a failed or endless lookup ends with an error, and leaving the page stops asking", async () => {
  const { signal } = new AbortController()
  await assert.rejects(awaitModels(answers({ status: "failed", models: [] }).next, signal, polling))

  const endless = answers(pending)
  await assert.rejects(awaitModels(endless.next, signal, polling))
  assert.equal(endless.calls.count, 5)

  const left = answers(pending)
  await assert.rejects(awaitModels(left.next, AbortSignal.abort(), polling))
  assert.equal(left.calls.count, 1)
})

void test("a saved model the provider no longer lists stays among the options", () => {
  const first = { id: DEFAULT_MODEL, label: "CurlyDots default (gpt-6.1-terra)" }
  const listed = { id: "gpt-6-luna", label: "gpt-6-luna" }
  assert.deepEqual(modelOptions([luna], null, "gpt-6.1-terra"), [first, listed])
  assert.deepEqual(modelOptions([luna], "gpt-6-luna", "gpt-6.1-terra"), [first, listed])
  assert.deepEqual(modelOptions([luna], "gpt-5", "gpt-6.1-terra"), [first, { id: "gpt-5", label: "gpt-5" }, listed])
})
