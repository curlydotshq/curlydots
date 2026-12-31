import { batchShare, formatUsd, marginRate, presetRange, toIsoDate } from "../src/modules/aiUsage/logic/report.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

const isoRange = (range) => range.map(toIsoDate)

await test("ledger micros format as dollars, keeping sub-cent precision", () => {
    assert.equal(formatUsd(0), "$0.00")
    assert.equal(formatUsd(3520), "$0.0035")
    assert.equal(formatUsd(-1250), "-$0.0013")
    assert.equal(formatUsd(649_600), "$0.65")
    assert.equal(formatUsd(1_234_567_890), "$1,234.57")
})

await test("batch share weighs hosted spend at list price, not request count", () => {
    const metrics = {
        platform_requests: 10,
        batch_requests: 1,
        list_price_usd_micros: 100_000,
        batch_list_price_usd_micros: 80_000,
    }
    assert.equal(batchShare(metrics), 0.8)
    assert.equal(batchShare({ ...metrics, list_price_usd_micros: 0, batch_list_price_usd_micros: 0 }), null)
    assert.equal(marginRate({ margin_usd_micros: 30, billed_usd_micros: 120 }), 0.25)
    assert.equal(marginRate({ margin_usd_micros: -30, billed_usd_micros: 120 }), -0.25)
    assert.equal(marginRate({ margin_usd_micros: -5, billed_usd_micros: 0 }), null)
})

await test("period presets include today and cross month and year boundaries", () => {
    const today = new Date(2027, 0, 3)
    assert.deepEqual(isoRange(presetRange("7d", today)), ["2026-12-28", "2027-01-03"])
    assert.deepEqual(isoRange(presetRange("30d", today)), ["2026-12-05", "2027-01-03"])
    assert.deepEqual(isoRange(presetRange("month", today)), ["2027-01-01", "2027-01-03"])
    assert.deepEqual(isoRange(presetRange("last-month", today)), ["2026-12-01", "2026-12-31"])
    const endOfMarch = new Date(2026, 2, 31)
  assert.deepEqual(isoRange(presetRange("last-month", endOfMarch)), ["2026-02-01", "2026-02-28"])
})
