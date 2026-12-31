import {
  changedFields,
  copySettings,
  fieldErrors,
  firstInvalidSection,
  validateSettings,
} from "../src/modules/projects/logic/settings/sections.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

const saved = {
  mode: 1,
  default_language: "en",
  translated_languages: [
    "de",
    "fr",
  ],
  target_language_rules: {
    de: "Use formal address.",
  },
  translation_rules: "Use short sentences.",
  translation_context: "A calendar",
  cdn_output_format: "json",
  cdn_output_transformer: "",
}

void test("settings drafts isolate edits and ignore empty overrides filled by the form", () => {
  const draft = copySettings(saved)
  assert.deepEqual(changedFields(draft, saved), [])
  draft.target_language_rules.de = ""
  draft.translated_languages.pop()
  draft.translation_context = "A diary"
  draft.cdn_output_format = "yaml"
  assert.deepEqual(changedFields(draft, saved), [
    "translated_languages",
    "translation_context",
    "target_language_rules",
    "cdn_output_format",
  ])
  assert.equal(saved.target_language_rules.de, "Use formal address.")
  assert.deepEqual(saved.translated_languages, [
    "de",
    "fr",
  ])
  assert.deepEqual(changedFields(copySettings(saved), saved), [])
})

void test("validation follows rail order and skips optional fields", () => {
  const draft = copySettings(saved)
  assert.deepEqual(validateSettings(draft), {})
  draft.translation_rules = " "
  draft.cdn_output_format = ""
  for (const languages of [
    [],
    [
      "de",
      "de",
    ],
    [
      "en",
    ],
  ]) {
    assert.equal(
      firstInvalidSection(
        validateSettings({
          ...draft,
          translated_languages: languages,
        }),
      ),
      "languages",
    )
  }
  assert.equal(firstInvalidSection(validateSettings(draft)), "prompt")
  draft.translation_rules = "Be concise."
  assert.equal(firstInvalidSection(validateSettings(draft)), "cdn")
})

void test("nested server errors map to the first affected section regardless of response order", () => {
  const errors = fieldErrors({
    cdn_output_transformer: [
      "Syntax error",
    ],
    "target_language_rules.fr": [
      "Too long",
    ],
    "translated_languages.1": [
      "Invalid language",
    ],
  })
  assert.equal(errors.target_language_rules, "Too long")
  assert.equal(errors.translated_languages, "Invalid language")
  assert.equal(firstInvalidSection(errors), "languages")
  assert.equal(
    firstInvalidSection(
      fieldErrors({
        "target_language_rules.fr": [
          "Too long",
        ],
      }),
    ),
    "prompt",
  )
  assert.equal(
    firstInvalidSection(
      fieldErrors({
        cdn_output_transformer: [
          "Syntax error",
        ],
      }),
    ),
    "cdn",
  )
})
