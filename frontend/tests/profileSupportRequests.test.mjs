import { buildSupportMailto, canRequestAccountSupport } from "../src/modules/settings/logic/supportRequests.ts"
import { SUPPORT_EMAIL } from "../src/siteLinks.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

void test("no address of the hosted version is built in", () => {
  assert.equal(SUPPORT_EMAIL, "")
})

void test("support requests section is shown only when billing is enabled", () => {
  assert.equal(canRequestAccountSupport({ billing_enabled: true }), true)
  assert.equal(canRequestAccountSupport({ billing_enabled: false }), false)
  assert.equal(canRequestAccountSupport({}), false)
  assert.equal(canRequestAccountSupport(null), false)
  assert.equal(canRequestAccountSupport(undefined), false)
})

void test("GDPR export mailto targets the support address with RFC 6068 CRLF encoding and account details", () => {
  const href = buildSupportMailto("gdpr-export", {
    email: "alice+dev@example.com",
    publicId: "usr_123",
  })

  assert.ok(href.startsWith(`mailto:${SUPPORT_EMAIL}?subject=`))
  assert.ok(!href.includes("+"), "uses %20 encoding instead of + for mail client compatibility")
  assert.ok(href.includes("%0D%0A"), "uses CRLF line breaks per RFC 6068")

  const query = new URL(href).searchParams
  assert.equal(query.get("subject"), "GDPR data export request")
  assert.equal(
    query.get("body"),
    "Hello,\r\n\r\nI would like to request a GDPR export of my personal data for my CurlyDots account.\r\n\r\nAccount email: alice+dev@example.com\r\nAccount ID: usr_123\r\n",
  )
})

void test("account deletion mailto targets the support address and omits blank account details", () => {
  const href = buildSupportMailto("account-deletion", {
    email: "  ",
    publicId: undefined,
  })

  assert.ok(href.startsWith(`mailto:${SUPPORT_EMAIL}?subject=`))

  const query = new URL(href).searchParams
  assert.equal(query.get("subject"), "Account deletion request")
  assert.equal(
    query.get("body"),
    "Hello,\r\n\r\nI would like to request the permanent deletion of my CurlyDots account.\r\n",
  )
})
