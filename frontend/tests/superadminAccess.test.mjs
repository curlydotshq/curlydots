import assert from "node:assert/strict"
import { describe, test } from "node:test"

import { isSuperadminUser, superadminRedirect } from "../src/modules/auth/access.ts"

void describe("superadmin access", () => {
  void test("only an explicit true flag counts as superadmin", () => {
    assert.equal(isSuperadminUser({ is_superadmin: true }), true)
    assert.equal(isSuperadminUser({ is_superadmin: false }), false)
    assert.equal(isSuperadminUser({}), false)
    assert.equal(isSuperadminUser({ is_superadmin: "true" }), false)
    assert.equal(isSuperadminUser({ is_superadmin: 1 }), false)
    assert.equal(isSuperadminUser(null), false)
    assert.equal(isSuperadminUser(undefined), false)
  })

  void test("superadmin routes redirect everyone else to the dashboard", () => {
    assert.equal(superadminRedirect({ superadmin: true }, { is_superadmin: false }), "/dashboard")
    assert.equal(superadminRedirect({ superadmin: true }, null), "/dashboard")
    assert.equal(superadminRedirect({ superadmin: true }, { is_superadmin: true }), null)
  })

  void test("routes without the superadmin flag are not affected", () => {
    assert.equal(superadminRedirect({}, { is_superadmin: false }), null)
    assert.equal(superadminRedirect({ superadmin: "yes" }, null), null)
  })
})
