import assert from "node:assert/strict"
import { test } from "node:test"

import {
  canSubmitTranslate,
  formatTranslateSummary,
  isInteractiveRowClickTarget,
  pausedReasonMessage,
  resolveTargetLanguages,
} from "../src/modules/translations/logic/actions.ts"

void test("pausedReasonMessage returns actionable text for paused reasons and null when active", () => {
  assert.equal(pausedReasonMessage(null), null)
  assert.match(pausedReasonMessage("insufficient_credit") ?? "", /no AI credit left/i)
  assert.match(pausedReasonMessage("payment_failed") ?? "", /failed payment/i)
  assert.match(pausedReasonMessage("key_rejected") ?? "", /rejected/i)
  assert.match(pausedReasonMessage("plan_required") ?? "", /Cloud plan/i)
  assert.match(pausedReasonMessage("spend_paused") ?? "", /paused/i)
  assert.match(pausedReasonMessage("other_reason") ?? "", /paused/i)
})

void test("resolveTargetLanguages returns undefined for all and filters invalid selections", () => {
  assert.equal(resolveTargetLanguages(["de", "fr"], true, ["de"]), undefined)
  assert.deepEqual(resolveTargetLanguages(["de", "fr"], false, ["de", "es"]), ["de"])
})

void test("canSubmitTranslate guards empty selections, missing targets, paused state, and empty custom languages", () => {
  assert.equal(canSubmitTranslate({ keyCount: 2, targetLanguages: ["de", "fr"], allLanguages: true, selectedLanguages: [], aiPausedReason: null }), true)
  assert.equal(canSubmitTranslate({ keyCount: 0, targetLanguages: ["de", "fr"], allLanguages: true, selectedLanguages: [], aiPausedReason: null }), false)
  assert.equal(canSubmitTranslate({ keyCount: 2, targetLanguages: [], allLanguages: true, selectedLanguages: [], aiPausedReason: null }), false)
  assert.equal(canSubmitTranslate({ keyCount: 2, targetLanguages: ["de", "fr"], allLanguages: true, selectedLanguages: [], aiPausedReason: "insufficient_credit" }), false)
  assert.equal(canSubmitTranslate({ keyCount: 2, targetLanguages: ["de", "fr"], allLanguages: false, selectedLanguages: [], aiPausedReason: null }), false)
  assert.equal(canSubmitTranslate({ keyCount: 2, targetLanguages: ["de", "fr"], allLanguages: false, selectedLanguages: ["de"], aiPausedReason: null }), true)
})

void test("formatTranslateSummary formats queued and skipped counts cleanly", () => {
  assert.equal(
    formatTranslateSummary({
      queued_translations: 1,
      queued_keys: 1,
      languages: ["de"],
      skipped_already_in_progress: 0,
      skipped_existing: 0,
      skipped_missing_source: 0,
    }),
    "Queued 1 translation across 1 key.",
  )

  assert.equal(
    formatTranslateSummary({
      queued_translations: 4,
      queued_keys: 2,
      languages: ["de", "fr"],
      skipped_already_in_progress: 1,
      skipped_existing: 2,
      skipped_missing_source: 1,
    }),
    "Queued 4 translations across 2 keys (1 already in progress, 2 skipped, 1 key missing source text).",
  )

  assert.equal(
    formatTranslateSummary({
      queued_translations: 0,
      queued_keys: 0,
      languages: [],
      skipped_already_in_progress: 2,
      skipped_existing: 0,
      skipped_missing_source: 0,
    }),
    "No translations queued (2 already in progress).",
  )
})

void test("isInteractiveRowClickTarget detects checkbox and button clicks safely", () => {
  assert.equal(isInteractiveRowClickTarget(null), false)
  assert.equal(isInteractiveRowClickTarget({}), false)
  assert.equal(
    isInteractiveRowClickTarget({
      closest: (selector) => (selector.includes(".p-checkbox") ? {} : null),
    }),
    true,
  )
  assert.equal(
    isInteractiveRowClickTarget({
      closest: () => null,
    }),
    false,
  )
})
