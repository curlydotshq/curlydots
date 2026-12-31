import assert from "node:assert/strict"
import { test } from "node:test"

import firstUpload from "../src/modules/translations/logic/firstUpload.ts"

void test("the upload command targets the project and reads its default language", () => {
  const upload = firstUpload("project-id", '{"l":"de-AT","f":"formal"}')
  assert.ok(upload.push.startsWith("curlydots translations push --project project-id "))
  assert.ok(upload.push.includes(" --source de-AT "))
  assert.equal(upload.file, "src/locales/de-AT.json")
  assert.ok(firstUpload("project-id", null).push.includes(" --source en "))
})

void test("a custom language cannot run anything when the command is pasted", () => {
  const { push } = firstUpload("project-id", `{"l":"und-x-a'; rm b","f":null}`)
  assert.ok(push.includes(String.raw` --source 'und-x-a'\''; rm b' `))
})

void test("the agent prompt names the project and its language", () => {
  const { prompt } = firstUpload("project-id", '{"l":"de","f":null}')
  assert.ok(prompt.includes("\n\nUse the CurlyDots project with the ID project-id. Its source language is de.\n\n"))
})
