import assert from "node:assert/strict"
import { test } from "node:test"

import { contextSnippets, nextQuestionId, pendingLanguages } from "../src/modules/translations/logic/questions.ts"

const translation = (changes) => ({
  language_code: "de",
  value: "Laden",
  is_ai_translation: true,
  effect: null,
  previous_value: null,
  answer_value: null,
  ...changes,
})

void test("code context from the CLI shows its files, and any other context shows as it is", () => {
  const context = JSON.stringify([
    { filePath: "src/Car.vue", lineNumber: 9, snippet: "<BatteryIcon />" },
    { filePath: "src/Bill.vue" },
    "plain usage",
    {},
    null,
  ])
  assert.deepEqual(contextSnippets(context), [
    { location: "src/Car.vue:9", code: "<BatteryIcon />" },
    { location: "src/Bill.vue", code: "" },
    { location: "", code: "plain usage" },
  ])
  assert.deepEqual(contextSnippets("Editor button"), [{ location: "", code: "Editor button" }])
  assert.deepEqual(contextSnippets('"quoted"'), [{ location: "", code: '"quoted"' }])
  assert.deepEqual(contextSnippets("  "), [])
  assert.deepEqual(contextSnippets(null), [])
})

void test("each language an answer still updates is named once", () => {
  const pending = { effect: "pending" }
  const keys = [
    { translations: [translation(pending), translation({ language_code: "fr", effect: "kept" })] },
    { translations: [translation(pending), translation({ language_code: "es", ...pending })] },
  ]
  assert.deepEqual(pendingLanguages({ keys }), ["de", "es"])
})

void test("after a decision the question below follows, then the ones skipped above", () => {
  const questions = [{ id: "a" }, { id: "b" }, { id: "c" }]
  assert.equal(nextQuestionId(questions, "b"), "c")
  assert.equal(nextQuestionId(questions, "c"), "a")
  assert.equal(nextQuestionId([{ id: "a" }], "a"), undefined)
})
