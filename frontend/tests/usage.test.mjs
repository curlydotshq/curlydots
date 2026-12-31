import { createServer } from "vite"
import { h } from "vue"
import { renderToString } from "vue/server-renderer"

import assert from "node:assert/strict"
import { test } from "node:test"

await test("usage shows only CurlyDots credit and keeps request details without billing", async (context) => {
  const vite = await createServer({
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
  })
  context.after(() => vite.close())
  const { default: UsageTotals } = await vite.ssrLoadModule("/src/modules/usage/components/UsageTotals.vue")
  const { default: UsageRecordsTable } = await vite.ssrLoadModule("/src/modules/usage/components/UsageRecordsTable.vue")
  const totals = {
    requests: 2,
    failed_requests: 1,
    team_key_requests: 1,
    charged_usd_micros: 3008,
    list_price_usd_micros: 8_000_000,
    input_tokens: 9876,
    output_tokens: 1234,
  }
  const request = {
    id: 1,
    created_at: "2026-12-01T00:00:00Z",
    project_name: "Shop",
    translation_key: "cart.title",
    language_code: "de",
    credential_source: "platform",
    provider: null,
    model: null,
    status: "succeeded",
    processing_mode: "batch",
    charged_usd_micros: 3008,
    list_price_usd_micros: 8_000_000,
  }
  const records = [
    request,
    {
      ...request,
      id: 2,
      credential_source: "team",
      provider: "openai",
      model: "own-key-model",
      status: "failed",
      charged_usd_micros: 0,
    },
  ]
  const renderUsage = async (billingEnabled) => {
    const summary = await renderToString(h(UsageTotals, { totals, billingEnabled, balanceMicros: 2_500_000 }))
    const table = await renderToString(h(UsageRecordsTable, { records, billingEnabled }))
    assert.match(summary, /1 failed.*1 with your key/)
    assert.match(table, /Shop.*cart\.title.*German.*CurlyDots.*Succeeded.*Your key.*own-key-model.*Failed/)
    assert.doesNotMatch(table, />Model</)
    assert.doesNotMatch(summary + table, /\$8|list price|markup|exchange rate|batch|tokens|9,876/i)
    return { summary, table }
  }
  const enabled = await renderUsage(true)
  assert.match(enabled.summary, /AI credit used.*\$0\.003008.*remaining.*\$2\.50/)
  assert.match(enabled.table, /AI credit used.*\$0\.003008.*Failed.*\$0\.00/)
  const disabled = await renderUsage(false)
  assert.doesNotMatch(disabled.summary + disabled.table, /credit|\$/i)
  const withoutBalance = await renderToString(h(UsageTotals, { totals, billingEnabled: true }))
  assert.doesNotMatch(withoutBalance, /remaining/)
})
