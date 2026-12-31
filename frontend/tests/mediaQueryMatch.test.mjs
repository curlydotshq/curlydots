import assert from "node:assert/strict"
import { describe, test } from "node:test"

import readMediaQueryMatch from "../src/composables/mediaQueryMatch.ts"
import { sourceUrlLabel } from "../src/modules/benchmarks/logic/format.ts"

void describe("initial media query match", () => {
  void test("reads the current match synchronously so the first render uses the right layout", () => {
    const queries = []
    const mobileMatchMedia = (query) => {
      queries.push(query)
      return { matches: query === "(max-width: 767px)" }
    }

    assert.equal(readMediaQueryMatch("(max-width: 767px)", mobileMatchMedia), true)
    assert.equal(readMediaQueryMatch("(min-width: 1200px)", mobileMatchMedia), false)
    assert.deepEqual(queries, ["(max-width: 767px)", "(min-width: 1200px)"])
  })

  void test("falls back to false when matchMedia is unavailable", () => {
    assert.equal(typeof globalThis.matchMedia, "undefined")
    assert.equal(readMediaQueryMatch("(max-width: 767px)"), false)
  })
})

void describe("source url labels", () => {
  void test("show the host instead of a long URL", () => {
    assert.equal(sourceUrlLabel("https://www.statmt.org/wmt19/translation-task.html?lang=de"), "statmt.org")
    assert.equal(sourceUrlLabel("http://example.org/corpus"), "example.org")
  })

  void test("keep short invalid values and shorten long ones", () => {
    assert.equal(sourceUrlLabel("not a url"), "not a url")
    assert.equal(sourceUrlLabel(`not-a-url-${"x".repeat(60)}`).length, 38)
  })
})
