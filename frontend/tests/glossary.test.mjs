import assert from "node:assert/strict"
import { test } from "node:test"

import { entryDraft, fieldErrors } from "../src/modules/translations/logic/glossary.ts"

const entry = {
  source_language: "en",
  target_language: "de",
  term: "grain",
  origin: "generated",
  senses: [
    { translation: "Knolle", meaning: "Kefir culture" },
    { translation: "Korn", meaning: "Cereal" },
  ],
}

void test("editing an entry does not change the listed one, and never sends its origin", () => {
  const draft = entryDraft(entry, "fr", "ja")
  draft.senses[0].translation = "Kefirknolle"
  assert.equal(entry.senses[0].translation, "Knolle")
  assert.deepEqual(Object.keys(draft).toSorted(), ["senses", "source_language", "target_language", "term"])
  assert.equal(draft.target_language, "de")
})

void test("a new entry starts with the given languages and one empty translation", () => {
  assert.deepEqual(entryDraft(null, "en", "ja"), {
    source_language: "en",
    target_language: "ja",
    term: "",
    senses: [{ translation: "", meaning: null }],
  })
})

void test("each refused field shows its first message", () => {
  assert.deepEqual(fieldErrors({ "senses.1.meaning": ["Add a hint", "Too long"], term: [] }), { "senses.1.meaning": "Add a hint" })
  assert.deepEqual(fieldErrors(undefined), {})
})
