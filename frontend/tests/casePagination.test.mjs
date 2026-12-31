import assert from "node:assert/strict"
import { describe, test } from "node:test"

import { isSameCaseSource, reloadPage } from "../src/modules/benchmarks/logic/casePagination.ts"

const source = { teamSlug: "async-avengers", datasetId: "wmt19" }

void describe("case table reload page", () => {
  void test("refreshing the same dataset keeps the current page", () => {
    assert.equal(reloadPage(source, { ...source }, { current_page: 2, last_page: 2 }), 2)
  })

  void test("the kept page is clamped to the available pages", () => {
    assert.equal(reloadPage(source, { ...source }, { current_page: 3, last_page: 2 }), 2)
    assert.equal(reloadPage(source, { ...source }, { current_page: 0, last_page: 0 }), 1)
  })

  void test("a new dataset, a new team or the first load start on page 1", () => {
    assert.equal(reloadPage(source, undefined, { current_page: 2, last_page: 2 }), 1)
    assert.equal(reloadPage(source, { ...source, datasetId: "starter" }, { current_page: 2, last_page: 2 }), 1)
    assert.equal(reloadPage(source, { ...source, teamSlug: "pixel-payload" }, { current_page: 2, last_page: 2 }), 1)
    assert.equal(reloadPage(source, { ...source }, null), 1)
  })

  void test("source comparison needs both team and dataset to match", () => {
    assert.equal(isSameCaseSource(source, { ...source }), true)
    assert.equal(isSameCaseSource(source, { ...source, datasetId: "other" }), false)
    assert.equal(isSameCaseSource(source, undefined), false)
  })
})
