import {
  formatRoleWithArticle,
  getAssignableRoleOption,
  getAssignableRoleOptions,
  getInvitationRoleDescription,
  getOwnerOnlyNote,
  getTeamRoleDefinitions,
} from "../src/modules/teams/logic/roles.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

void test("assignable role options expose only member and admin with accurate descriptions", () => {
  const options = getAssignableRoleOptions()

  assert.deepEqual(
    options.map((option) => option.value),
    ["member", "admin"],
  )

  const member = getAssignableRoleOption("member")
  assert.equal(member.label, "Member")
  assert.match(member.description, /project/i)
  assert.match(member.description, /API tokens/i)

  const admin = getAssignableRoleOption("admin")
  assert.equal(admin.label, "Admin")
  assert.match(admin.description, /rename and delete projects/i)
  assert.match(admin.description, /change roles/i)
  assert.match(admin.description, /remove non-owner members/i)
  assert.match(admin.description, /revoke invitations/i)
  assert.match(admin.description, /team API tokens/i)
})

void test("team role definitions cover Member, Admin, and Owner and adapt to billing_enabled", () => {
  const hosted = getTeamRoleDefinitions(true)
  assert.deepEqual(
    hosted.map((role) => role.value),
    ["member", "admin", "owner"],
  )

  const hostedText = hosted.map((role) => [role.summary, ...role.capabilities, role.note ?? ""].join(" ")).join(" ")
  assert.match(hostedText, /billing/i)

  const hostedAdmin = hosted.find((role) => role.value === "admin")
  assert.ok(hostedAdmin)
  assert.match(hostedAdmin.capabilities.join(" "), /rename and delete projects/i)
  assert.match(hostedAdmin.note ?? "", /cannot invite or resend invitations/i)
  assert.match(hostedAdmin.note ?? "", /billing/i)

  const hostedOwner = hosted.find((role) => role.value === "owner")
  assert.ok(hostedOwner)
  assert.match(hostedOwner.capabilities.join(" "), /invite new members and resend pending invitations/i)
  assert.match(hostedOwner.capabilities.join(" "), /AI provider key/i)
  assert.match(hostedOwner.capabilities.join(" "), /billing portal/i)

  const selfHosted = getTeamRoleDefinitions(false)
  const selfHostedText = selfHosted
    .map((role) => [role.summary, ...role.capabilities, role.note ?? ""].join(" "))
    .join(" ")
  assert.doesNotMatch(selfHostedText, /billing/i)
})

void test("owner-only note adapts to billing_enabled", () => {
  assert.match(getOwnerOnlyNote(true), /billing/i)
  assert.match(getOwnerOnlyNote(true), /invite or resend invitations/i)
  assert.match(getOwnerOnlyNote(true), /AI provider key/i)

  assert.doesNotMatch(getOwnerOnlyNote(false), /billing/i)
  assert.match(getOwnerOnlyNote(false), /invite or resend invitations/i)
  assert.match(getOwnerOnlyNote(false), /AI provider key/i)
})

void test("formatRoleWithArticle uses the right English indefinite article for every role", () => {
  assert.equal(formatRoleWithArticle("member"), "a Member")
  assert.equal(formatRoleWithArticle("admin"), "an Admin")
  assert.equal(formatRoleWithArticle("owner"), "an Owner")
})

void test("invitation role descriptions summarize Member and Admin capabilities", () => {
  const memberCopy = getInvitationRoleDescription("member")
  assert.match(memberCopy, /^As a Member,/u)
  assert.match(memberCopy, /API tokens/i)

  const adminCopy = getInvitationRoleDescription("admin")
  assert.match(adminCopy, /^As an Admin,/u)
  assert.match(adminCopy, /renaming and deleting projects/i)
  assert.match(adminCopy, /revoking invitations/i)
  assert.doesNotMatch(adminCopy, /billing/i)
})
