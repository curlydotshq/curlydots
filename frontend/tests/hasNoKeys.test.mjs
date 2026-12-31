import hasNoKeys from "../src/modules/translations/logic/hasNoKeys.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

const filters = { search: null, missing_only: false, qa: null, sort: "key_asc" }
const meta = (total) => ({ current_page: 1, last_page: 1, per_page: 15, total })

void test("a project without keys is empty once its list has loaded", () => {
  assert.equal(hasNoKeys(meta(0), filters), true)
  assert.equal(hasNoKeys(meta(1), filters), false)
  assert.equal(hasNoKeys(null, filters), false)
})

void test("a filter without results does not make the project empty", () => {
  for (const active of [{ search: "zzz" }, { missing_only: true }, { qa: "error" }, { qa: "warning" }]) {
    assert.equal(hasNoKeys(meta(0), { ...filters, ...active }), false, JSON.stringify(active))
  }
})
