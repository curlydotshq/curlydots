import assert from "node:assert/strict"
import { test } from "node:test"

import { dailyChartConfig } from "../src/logic/dailyChart.ts"

const usd = (value) => `$${value}`
const chart = {
  days: ["2026-12-01", "2026-12-02"],
  series: [
    { name: "Cost", type: "bar", color: "#111111", data: [1, 2], format: usd },
    { name: "Margin", type: "bar", color: "#222222", data: [3, 4], format: usd },
    { name: "Share", type: "line", color: "#ffffff", dash: 4, axis: "right", data: [null, 50], format: (value) => (value === null ? "—" : `${value}%`) },
  ],
  left: { title: "USD", format: usd },
  right: { max: 100, format: (value) => `${value}%` },
}

void test("bars stack and lines are drawn above them on their own axis", () => {
  const { type, data } = dailyChartConfig(chart)
  const [cost, margin, share] = data.datasets
  assert.equal(type, "bar")
  assert.equal(cost.stack, margin.stack)
  assert.notEqual(share.stack, cost.stack)
  assert.equal(share.yAxisID, "right")
  assert.deepEqual(share.borderDash, [4, 4])
  assert.ok(share.order < cost.order)
})

void test("lines never add up, even on the stacked axis", () => {
  const series = ["A", "B"].map((name) => ({ name, type: "line", color: "#ffffff", data: [1, 2], format: usd }))
  const { type, data, options } = dailyChartConfig({ ...chart, series, right: undefined })
  assert.equal(type, "line")
  assert.equal(new Set(data.datasets.map((dataset) => dataset.stack)).size, 2)
  assert.equal(options.scales.right, undefined)
})

void test("the tooltip uses the format of each series and keeps missing values", () => {
  const { label } = dailyChartConfig(chart).options.plugins.tooltip.callbacks
  assert.equal(label({ datasetIndex: 0, dataIndex: 1 }), " Cost: $2")
  assert.equal(label({ datasetIndex: 2, dataIndex: 0 }), " Share: —")
})
