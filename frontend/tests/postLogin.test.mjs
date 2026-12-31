import assert from "node:assert/strict"
import { test } from "node:test"

import { localPath, postLoginPath } from "../src/modules/auth/logic/postLogin.ts"

const invitation = { checkPendingInvitation: async () => ({ uuid: "u1", token: "a b" }) }
const noInvitation = { checkPendingInvitation: async () => null }

await test("only paths inside the app are accepted as redirect targets", () => {
  assert.equal(localPath("/cli/pair?code=ABC"), "/cli/pair?code=ABC")
  for (const target of ["//example.invalid", String.raw`/\example.invalid`, "https://example.invalid", "teams", "/a\nb", "", null, ["/teams"]]) {
    assert.equal(localPath(target), null, String(target))
  }
})

await test("an explicit target wins over a pending invitation, an invalid one does not", async () => {
  assert.equal(await postLoginPath("/cli/pair?code=ABC", invitation), "/cli/pair?code=ABC")
  assert.equal(await postLoginPath("//example.invalid", invitation), "/invitations/u1?token=a%20b")
  assert.equal(await postLoginPath("//example.invalid", noInvitation), "/dashboard")
})
