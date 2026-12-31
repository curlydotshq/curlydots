import assert from "node:assert/strict"
import { test } from "node:test"
import { blockedTranslationMessage, pollInterval, projectRoute, qaLinks, summary } from "../src/modules/dashboard/logic/status.ts"

const healthy = { is_translating: false, missing_translations: 0, qa_errors: 0, qa_warnings: 0, needs_setup_issues: [] }

await test("dashboard counts projects needing attention once and separates active translation", () => {
  assert.equal(summary([healthy]), "1 project · All caught up")
  const missing = { ...healthy, missing_translations: 10 }
  const active = { ...missing, is_translating: true }
  const setup = { ...missing, needs_setup_issues: ["missing_translation_rules", "no_target_languages"] }
  assert.equal(summary([healthy, active, setup]), "3 projects · 1 translating, 1 needs attention")
  assert.equal(summary([setup, missing]), "2 projects · 2 need attention")
  assert.equal(summary([{ ...healthy, qa_errors: 1 }, { ...healthy, qa_warnings: 3 }]), "2 projects · 1 needs attention")
  assert.equal(summary([{ ...missing, is_starting: true }]), "1 project · 1 translating")
})

await test("dashboard links errors and warnings to the translations that have them", () => {
  const project = { ...healthy, team_slug: "team", project_slug: "site" }
  assert.deepEqual(qaLinks(project), [])
  assert.deepEqual(qaLinks({ ...project, qa_errors: 1, qa_warnings: 1200 }).map(({ label, to }) => [label, to.name, to.query]), [
    ["1 error", "project-translations", { qa: "error" }],
    ["1,200 warnings", "project-translations", { qa: "warning" }],
  ])
})

await test("dashboard links use the project's own team and slug", () => {
  for (const page of ["translations", "settings"]) {
    assert.deepEqual(projectRoute({ team_slug: "team", project_slug: "site" }, page), {
      name: `project-${page}`,
      params: { teamSlug: "team", projectSlug: "site" },
    })
  }
})

await test("dashboard polling follows active work, missing translations and completion", () => {
  const missing = { ...healthy, missing_translations: 1 }
  assert.equal(pollInterval([]), false)
  assert.equal(pollInterval([healthy]), false)
  assert.equal(pollInterval([healthy, missing]), 30_000)
  assert.equal(pollInterval([missing, { ...healthy, is_translating: true }]), 5000)
  assert.equal(pollInterval([{ ...missing, is_starting: true }]), 5000)
})

await test("dashboard explains why AI translation did not start", () => {
  assert.equal(blockedTranslationMessage(null), null)
  assert.match(blockedTranslationMessage("model_not_priced"), /not yet available for billing/)
  assert.match(blockedTranslationMessage("insufficient_credit"), /no AI credit$/)
  assert.doesNotMatch(blockedTranslationMessage("waiting_for_running"), /paused/i)
  assert.match(blockedTranslationMessage("spend_paused"), /paused on our side/)
  assert.match(blockedTranslationMessage("payment_failed"), /payment failed/)
  assert.doesNotMatch(blockedTranslationMessage("spend_paused"), /used up/)
  assert.equal(blockedTranslationMessage("something_new"), "AI translation did not start for this team.")
})
