import assert from "node:assert/strict"
import { describe, test } from "node:test"

import { extraUsageLabel, formatCost } from "../src/modules/benchmarks/logic/format.ts"
import { isBlindActive, isRunActive, pipelineLabel, runNeedsPolling } from "../src/modules/benchmarks/logic/overview.ts"

const statusCounts = (overrides = {}) => ({
  pending: 0,
  processing: 0,
  completed: 0,
  failed: 0,
  cancelled: 0,
  ...overrides,
})

const run = ({ status = "completed", counts = {}, reviewed = 0, total = 2 } = {}) => ({
  id: "run-1",
  status,
  pipeline: { id: "pipeline-abcdef", name: "Secret pipeline", version: 1, stages: [{ model: "secret-model" }] },
  summary: { total, reviewed, finished: total, status_counts: statusCounts(counts) },
})

void describe("run polling", () => {
  void test("queued and running runs are polled", () => {
    assert.equal(runNeedsPolling(run({ status: "pending", counts: { pending: 2 } })), true)
    assert.equal(runNeedsPolling(run({ status: "running", counts: { processing: 1, completed: 1 } })), true)
  })

  void test("cancelled runs keep polling while in-flight cases are still processing", () => {
    const cancelled = run({ status: "cancelled", counts: { processing: 1, cancelled: 1 } })

    assert.equal(isRunActive(cancelled), false)
    assert.equal(runNeedsPolling(cancelled), true)
  })

  void test("polling stops once every case is terminal", () => {
    assert.equal(runNeedsPolling(run({ status: "cancelled", counts: { failed: 1, cancelled: 1 } })), false)
    assert.equal(runNeedsPolling(run({ status: "completed", counts: { completed: 2 } })), false)
  })
})

void describe("blind mode", () => {
  void test("hides pipeline identity until every case is reviewed", () => {
    const unreviewed = run({ reviewed: 1, total: 2 })
    const reviewed = run({ reviewed: 2, total: 2 })

    assert.equal(isBlindActive(unreviewed, true), true)
    assert.equal(isBlindActive(unreviewed, false), false)
    assert.equal(isBlindActive(reviewed, true), false)

    const label = pipelineLabel(unreviewed, isBlindActive(unreviewed, true))
    assert.ok(!label.includes("Secret pipeline"))
    assert.ok(!label.includes("secret-model"))
  })
})

void describe("usage categories", () => {
  void test("only non-zero cached-input and reasoning tokens are listed", () => {
    assert.equal(extraUsageLabel(null), "")
    assert.equal(extraUsageLabel({ cache_read_input_tokens: 0, cache_write_input_tokens: null, thought_tokens: 0 }), "")
    assert.equal(
      extraUsageLabel({ cache_read_input_tokens: 1024, cache_write_input_tokens: 0, thought_tokens: 64 }),
      "1,024 cached input read · 64 reasoning",
    )
  })

  void test("unknown cost is never shown as zero", () => {
    assert.equal(formatCost(null), "Unknown")
    assert.equal(formatCost(0), "$0.00")
  })
})
