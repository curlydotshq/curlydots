import assert from "node:assert/strict"
import test from "node:test"
import { chromium } from "playwright"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"
const teamApiPath = "/api/teams/async-avengers/benchmarks"
const fixtureRunId = "blind-fixture-run"
const secretPipelineName = "Secret Generator Pipeline"
const secretModel = "secret-generator-model-x"

const outcome = {
  counts: { acceptable: 1, minor: 0, major: 0, critical: 0, needs_context: 0, unjudged: 0 },
  acceptable_rate: 1,
  major_or_critical_rate: 0,
}

const secretStage = {
  role: "translate",
  provider: "anthropic",
  model: secretModel,
  instructions: null,
  input_price_per_million: null,
  output_price_per_million: null,
}

const fixtureRun = {
  id: fixtureRunId,
  status: "completed",
  split: "test",
  direction: "en-de",
  max_cases: 1,
  case_count: 1,
  dataset: { id: "blind-fixture-dataset", name: "Blind fixture dataset", version: 1, still_exists: false },
  pipeline: { id: "fixture-pipeline-id", name: secretPipelineName, version: 1, stages: [secretStage] },
  judge: {
    provider: "openai",
    model: "fixture-judge-model",
    input_price_per_million: null,
    output_price_per_million: null,
    rubric_version: "v2",
    rubric_hash: "fixture",
  },
  dataset_version: 1,
  case_fingerprint: "fixture",
  judge_fingerprint: "fixture",
  created_by: "Fixture",
  created_at: "2026-11-01T10:00:00+00:00",
  started_at: "2026-11-01T10:00:00+00:00",
  finished_at: "2026-11-01T10:01:00+00:00",
  summary: {
    total: 1,
    finished: 1,
    status_counts: { pending: 0, processing: 0, completed: 1, failed: 0, cancelled: 0 },
    execution_failures: 0,
    judge_failures: 0,
    reviewed: 0,
    auto: outcome,
    effective: outcome,
    by_direction: { "en-de": { total: 1, effective: outcome } },
    usage: {
      pipeline_prompt_tokens: 10,
      pipeline_completion_tokens: 5,
      judge_prompt_tokens: 20,
      judge_completion_tokens: 5,
      pipeline_cost: null,
      judge_cost: null,
      avg_pipeline_latency_ms: 100,
      avg_judge_latency_ms: 100,
    },
  },
}

const fixtureResult = {
  id: "blind-result-1",
  position: 1,
  direction: "en-de",
  status: "completed",
  failure_stage: null,
  error_message: null,
  case: {
    case_id: null,
    external_id: "blind-case-1",
    source_language: "en",
    target_language: "de",
    formality: null,
    domain: "ui",
    split: "test",
    source_text: "Save the fixture.",
    instructions: null,
    context: null,
    code_context: null,
    references: [],
    metadata: null,
  },
  case_still_exists: false,
  final_translation: "Faithful fixture translation.",
  stages: [
    {
      index: 0,
      role: "translate",
      provider: "anthropic",
      model: secretModel,
      input: null,
      output: "Stage output fixture.",
      notes: null,
      prompt_tokens: 10,
      completion_tokens: 5,
      cache_read_input_tokens: null,
      cache_write_input_tokens: null,
      thought_tokens: null,
      latency_ms: 100,
      cost: null,
      cost_unknown_reason: "No explicit input and output rates are configured.",
      error: null,
    },
  ],
  judge: {
    verdict: "acceptable",
    rationale: "Fixture rationale.",
    errors: [],
    error: null,
    raw: null,
    usage: { prompt_tokens: 20, completion_tokens: 5 },
    cost_unknown_reason: "No explicit input and output rates are configured.",
  },
  usage: {
    pipeline_prompt_tokens: 10,
    pipeline_completion_tokens: 5,
    pipeline_cost: null,
    pipeline_latency_ms: 100,
    judge_prompt_tokens: 20,
    judge_completion_tokens: 5,
    judge_cost: null,
    judge_latency_ms: 100,
  },
  human_verdict: null,
  human_reviews: [],
  reviewed_at: null,
  is_reviewed: false,
  effective_verdict: "acceptable",
}

const runsListPattern = new RegExp(`${teamApiPath}/runs(\\?.*)?$`)
const fixtureDetailPattern = new RegExp(`${teamApiPath}/runs/${fixtureRunId}(\\?.*)?$`)

/**
 * Injects an unreviewed completed run into real API responses, so CORS and auth stay
 * real and no model is ever called.
 */
const installRunFixtures = async (page) => {
  await page.route(runsListPattern, async (route) => {
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    const response = await route.fetch()
    const body = await response.json()
    await route.fulfill({ response, json: { ...body, data: [fixtureRun, ...body.data] } })
  })

  await page.route(fixtureDetailPattern, async (route) => {
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    const listUrl = route.request().url().replace(/\/runs\/[^/?]+.*$/, "/runs")
    const response = await route.fetch({ url: listUrl })
    await route.fulfill({ response, json: { data: { run: fixtureRun, results: [fixtureResult] }, message: null } })
  })
}

const login = async (page) => {
  await page.goto(`${baseUrl}/login`, { waitUntil: "domcontentloaded" })
  await page.getByLabel("Email").fill("local@curlydots.com")
  await page.locator("input[type='password']").first().fill("secret")
  await page.getByRole("button", { name: "Sign in" }).click()
  await page.waitForURL(/\/(?:dashboard|teams|t\/[^/]+\/projects)$/)
}

void test("blind mode chosen on the runs list stays active in the run drawer and review stages", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()

  try {
    await installRunFixtures(page)
    await login(page)
    await page.goto(`${baseUrl}/t/async-avengers/benchmarks`, { waitUntil: "domcontentloaded" })
    await page.getByRole("heading", { name: "Translation benchmarks" }).waitFor({ state: "visible" })
    await page.getByRole("tab", { name: "Runs" }).click()

    const row = page.getByRole("row").filter({ hasText: "Blind fixture dataset" })
    await row.getByText(secretPipelineName).waitFor({ state: "visible" })

    const drawerHeading = page.getByRole("heading", { name: `Run ${fixtureRunId.slice(0, 8)}` })
    const rowCheckbox = row.getByRole("checkbox")
    await rowCheckbox.click()
    await page.getByRole("button", { name: "Compare (1)" }).waitFor({ state: "visible" })
    assert.equal(await drawerHeading.count(), 0, "selecting a row must not open the run")
    await rowCheckbox.click()
    await page.getByRole("button", { name: "Compare (0)" }).waitFor({ state: "visible" })

    const listBlindToggle = page.getByRole("switch", { name: "Blind labels until reviewed" })
    await listBlindToggle.click()
    assert.equal(await listBlindToggle.isChecked(), true)
    assert.equal(await row.getByText(secretPipelineName).count(), 0)
    assert.equal(await row.getByText(secretModel).count(), 0)

    await row.getByText("Blind fixture dataset").click()
    await drawerHeading.waitFor({ state: "visible" })

    const drawer = page.locator(".run-drawer")
    await drawer.getByText("Faithful fixture translation.").waitFor({ state: "visible" })
    assert.equal(await page.getByRole("switch", { name: "Blind mode" }).isChecked(), true)

    const drawerText = await drawer.textContent()
    assert.ok(!drawerText.includes(secretPipelineName), "drawer must not reveal the pipeline name")
    assert.ok(!drawerText.includes(secretModel), "drawer must not reveal the generating model")

    await drawer.getByRole("button", { name: "Review case blind-case-1" }).click()
    const dialog = page.getByRole("dialog", { name: "Case blind-case-1" })
    await dialog.waitFor({ state: "visible" })
    await dialog.getByText("Pipeline stages (1)").click()
    await dialog.getByText("Stage output fixture.").waitFor({ state: "visible" })

    const dialogText = await dialog.textContent()
    assert.ok(!dialogText.includes(secretModel), "review stages must not reveal the generating model")
    assert.ok(!dialogText.includes(secretPipelineName))

    await dialog.getByRole("button", { name: "Close" }).last().click()
    await dialog.waitFor({ state: "hidden" })

    await drawer.getByRole("button", { name: "Close" }).first().click()
    await drawerHeading.waitFor({ state: "hidden" })

    assert.equal(await listBlindToggle.isChecked(), true, "closing the drawer keeps blind mode on")
    assert.equal(await row.getByText(secretPipelineName).count(), 0)

    await listBlindToggle.click()
    await row.getByText(secretPipelineName).waitFor({ state: "visible" })
  } finally {
    await context.close()
    await browser.close()
  }
})

const decisionLabels = ["Acceptable", "Minor", "Major", "Critical", "Needs context"]

/**
 * Measures every rating label against each ancestor that clips horizontally
 * (the toggle button itself uses overflow: hidden), up to the dialog.
 */
const clippedDecisionLabels = async (page) =>
  page.evaluate(() => {
    const dialogElement = document.querySelector(".p-dialog.review-dialog")
    const labels = [...document.querySelectorAll(".review-dialog .decision-picker .p-togglebutton-label")]

    return labels
      .filter((label) => {
        const labelRect = label.getBoundingClientRect()
        let ancestor = label.parentElement

        while (ancestor && ancestor !== dialogElement) {
          const style = getComputedStyle(ancestor)
          if (style.overflowX !== "visible" || style.overflow !== "visible") {
            const ancestorRect = ancestor.getBoundingClientRect()
            if (labelRect.left < ancestorRect.left - 0.5 || labelRect.right > ancestorRect.right + 0.5) {
              return true
            }
          }
          ancestor = ancestor.parentElement
        }

        const button = label.closest(".p-togglebutton")
        return button !== null && button.scrollWidth > button.clientWidth + 1
      })
      .map((label) => label.textContent?.trim() ?? "")
  })

const boxOf = async (locator) => {
  const box = await locator.boundingBox()
  assert.ok(box, "expected a rendered element")
  return box
}

void test("mobile review dialog is full screen with readable ratings and an unobstructed footer", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: { width: 390, height: 844 } })
  const page = await context.newPage()

  try {
    await installRunFixtures(page)
    await login(page)
    await page.goto(`${baseUrl}/t/async-avengers/benchmarks`, { waitUntil: "domcontentloaded" })
    await page.getByRole("heading", { name: "Translation benchmarks" }).waitFor({ state: "visible" })
    await page.getByRole("tab", { name: "Runs" }).click()

    const row = page.getByRole("row").filter({ hasText: "Blind fixture dataset" })
    await row.getByText("Blind fixture dataset").click()
    const drawer = page.locator(".run-drawer")
    await drawer.getByRole("button", { name: "Review case blind-case-1" }).click()

    const dialog = page.getByRole("dialog", { name: "Case blind-case-1" })
    await dialog.waitFor({ state: "visible" })

    try {
      await page.waitForFunction(
        () => {
          const rect = document.querySelector(".p-dialog.review-dialog")?.getBoundingClientRect()
          return rect !== undefined && rect.width >= 389 && rect.height >= 843
        },
        null,
        { timeout: 3000 },
      )
    } catch {
      // The assertions below report the measured size if the open animation never settles.
    }

    const dialogBox = await boxOf(page.locator(".p-dialog.review-dialog"))
    assert.ok(dialogBox.x <= 1 && dialogBox.y <= 1, `dialog should start at the viewport corner (${dialogBox.x}, ${dialogBox.y})`)
    assert.ok(dialogBox.width >= 389 && dialogBox.height >= 843, `dialog should fill the viewport (${dialogBox.width}x${dialogBox.height})`)

    const saveButton = dialog.getByRole("button", { name: "Save review" })
    const saveHint = dialog.getByText("Choose a rating to save")
    assert.equal(await saveButton.isDisabled(), true, "no decision is preselected")
    await saveHint.waitFor({ state: "visible" })

    await dialog.getByRole("button", { name: "Acceptable", exact: true }).scrollIntoViewIfNeeded()
    assert.deepEqual(await clippedDecisionLabels(page), [], "every rating label must be fully visible")

    const buttonLabels = await Promise.all(decisionLabels.map((label) =>
      dialog.getByRole("button", { name: label, exact: true }).textContent(),
    ))
    assert.deepEqual(buttonLabels.map((text) => text.trim()), decisionLabels)

    const minor = dialog.getByRole("button", { name: "Minor", exact: true })
    await minor.click()
    assert.equal(await minor.getAttribute("aria-pressed"), "true")
    assert.equal(await saveButton.isDisabled(), false)
    await saveHint.waitFor({ state: "hidden" })

    const needsContext = dialog.getByRole("button", { name: "Needs context", exact: true })
    await needsContext.click()
    assert.equal(await needsContext.getAttribute("aria-pressed"), "true")
    await needsContext.click()
    assert.equal(await saveButton.isDisabled(), true, "deselecting returns to no decision")
    await saveHint.waitFor({ state: "visible" })

    const approvalLabel = dialog.getByText("Add as approved reference", { exact: false })
    await approvalLabel.scrollIntoViewIfNeeded()
    assert.equal(await dialog.locator("#review-approve").isChecked(), false)

    const footer = page.locator(".review-dialog .p-dialog-footer")
    const content = page.locator(".review-dialog .p-dialog-content")
    const footerBox = await boxOf(footer)
    const approvalBox = await boxOf(approvalLabel)
    assert.ok(approvalBox.y + approvalBox.height <= footerBox.y + 0.5, "approval text must not sit under the footer")

    await content.evaluate((element) => {
      element.scrollTop = element.scrollHeight
    })
    const contentBox = await boxOf(content)
    assert.ok(contentBox.y + contentBox.height <= footerBox.y + 0.5, "scrolling content must end above the footer")

    const footerBackground = await footer.evaluate((element) => getComputedStyle(element).backgroundColor)
    assert.notEqual(footerBackground, "rgba(0, 0, 0, 0)", "footer needs a solid background")

    const approvalReachable = await approvalLabel.evaluate((element) => {
      element.scrollIntoView({ block: "center" })
      const rect = element.getBoundingClientRect()
      const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2)
      return hit !== null && (hit === element || element.contains(hit))
    })
    assert.equal(approvalReachable, true, "approval controls must not be covered")

    await dialog.getByRole("button", { name: "Close" }).last().click()
    await dialog.waitFor({ state: "hidden" })
  } finally {
    await context.close()
    await browser.close()
  }
})

const fixtureDatasetId = "blind-fixture-dataset"
const approvedReferenceText = "Faithful fixture translation."

const fixtureReference = (id, text, status) => ({
  id,
  text,
  status,
  origin: status === "human_verified" ? "review_approved" : "authored",
  provenance: "E2E fixture",
  added_in_version: 1,
  approved_by_user_id: null,
  approved_by_name: status === "human_verified" ? "Local CurlyDots Dev" : null,
  approved_at: null,
  source_result_id: null,
})

/**
 * In-memory dataset and review state behind mocked endpoints. Nothing is saved to the
 * preview database and no provider is called.
 */
const createReviewState = () => ({
  datasetVersion: 1,
  references: [fixtureReference("fixture-ref-1", "Speichere das Fixture.", "unverified")],
  reviewed: false,
  datasetDetailRequests: 0,
  reviewPayloads: [],
})

const fixtureDatasetSummary = (state) => {
  const verified = state.references.filter((reference) => reference.status === "human_verified").length

  return {
    id: fixtureDatasetId,
    name: "Blind fixture dataset",
    description: null,
    version: state.datasetVersion,
    source_url: null,
    license: null,
    provenance: "E2E fixture",
    case_count: 1,
    directions: { "en-de": 1 },
    splits: { test: 1 },
    domains: ["ui"],
    reference_status: verified > 0 ? "mixed" : "unverified",
    reference_counts: { unverified: state.references.length - verified, human_verified: verified },
    changelog: [{ version: state.datasetVersion, change: "fixture", summary: "Fixture state.", user_id: null, user_name: null, at: "2026-11-01T10:00:00+00:00" }],
    created_at: "2026-11-01T10:00:00+00:00",
  }
}

const reviewedFixtureResult = (state) => ({
  ...fixtureResult,
  case_still_exists: true,
  human_verdict: state.reviewed ? "acceptable" : null,
  is_reviewed: state.reviewed,
  reviewed_at: state.reviewed ? "2026-11-01T11:00:00+00:00" : null,
  human_reviews: state.reviewed
    ? [
        {
          id: "fixture-review-1",
          decision: "acceptable",
          preference_only: false,
          notes: null,
          reviewer_id: null,
          reviewer_name: "Local CurlyDots Dev",
          created_at: "2026-11-01T11:00:00+00:00",
          approved_reference: { reference_id: "fixture-ref-2", text: approvedReferenceText, dataset_version: state.datasetVersion },
        },
      ]
    : [],
})

const corsJson = async (route, status, json) => {
  const requestHeaders = await route.request().allHeaders()
  const origin = requestHeaders.origin ?? new URL(baseUrl).origin

  await route.fulfill({
    status,
    headers: { "access-control-allow-origin": origin, "access-control-allow-credentials": "true" },
    json,
  })
}

const installReviewFixtures = async (page, state) => {
  await page.route(new RegExp(`${teamApiPath}/datasets(\\?.*)?$`), async (route) => {
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    const response = await route.fetch()
    const body = await response.json()
    await route.fulfill({ response, json: { ...body, data: [fixtureDatasetSummary(state), ...body.data] } })
  })

  await page.route(new RegExp(`${teamApiPath}/datasets/${fixtureDatasetId}(\\?.*)?$`), async (route) => {
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    state.datasetDetailRequests += 1
    await corsJson(route, 200, {
      data: {
        dataset: fixtureDatasetSummary(state),
        cases: [
          {
            id: "fixture-case-1",
            external_id: "blind-case-1",
            direction: "en-de",
            source_language: "en",
            target_language: "de",
            formality: null,
            domain: "ui",
            split: "test",
            source_text: "Save the fixture.",
            instructions: null,
            context: null,
            code_context: null,
            references: state.references,
            metadata: null,
            added_in_version: 1,
          },
        ],
        pagination: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
      },
      message: null,
    })
  })

  await page.route(fixtureDetailPattern, async (route) => {
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    const reviewedCount = state.reviewed ? 1 : 0
    await corsJson(route, 200, {
      data: { run: { ...fixtureRun, summary: { ...fixtureRun.summary, reviewed: reviewedCount } }, results: [reviewedFixtureResult(state)] },
      message: null,
    })
  })

  await page.route(new RegExp(`${teamApiPath}/runs/${fixtureRunId}/results/${fixtureResult.id}/reviews$`), async (route) => {
    if (route.request().method() !== "POST") {
      await route.continue()
      return
    }

    const payload = route.request().postDataJSON()
    state.reviewPayloads.push(payload)
    state.reviewed = true
    state.datasetVersion += 1
    state.references = [...state.references, fixtureReference("fixture-ref-2", payload.reference_text, "human_verified")]

    await corsJson(route, 201, {
      data: reviewedFixtureResult(state),
      message: "Review saved and reference approved. The dataset version was updated; this run keeps its original snapshot.",
    })
  })
}

void test("approving a reference in review refreshes dataset versions, cases and the new run dialog", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()
  const state = createReviewState()

  try {
    await installRunFixtures(page)
    await installReviewFixtures(page, state)
    await login(page)
    await page.goto(`${baseUrl}/t/async-avengers/benchmarks`, { waitUntil: "domcontentloaded" })
    await page.getByRole("heading", { name: "Translation benchmarks" }).waitFor({ state: "visible" })

    const datasetItem = page.locator(".dataset-item").filter({ hasText: "Blind fixture dataset" })
    await datasetItem.getByText("v1 · 1 cases").waitFor({ state: "visible" })
    await datasetItem.click()
    await page.getByText("Version 1", { exact: true }).waitFor({ state: "visible" })
    await page.getByText("Speichere das Fixture.").waitFor({ state: "visible" })
    assert.equal(await page.getByText("+1 more").count(), 0)
    const detailRequestsBeforeReview = state.datasetDetailRequests

    await page.getByRole("tab", { name: "Runs" }).click()
    await page.getByRole("row").filter({ hasText: "Blind fixture dataset" }).getByText("Blind fixture dataset").click()
    const drawer = page.locator(".run-drawer")
    await drawer.getByRole("button", { name: "Review case blind-case-1" }).click()

    const dialog = page.getByRole("dialog", { name: "Case blind-case-1" })
    await dialog.waitFor({ state: "visible" })
    await dialog.getByRole("button", { name: "Acceptable", exact: true }).click()
    await dialog.locator("#review-approve").check()
    await dialog.getByRole("button", { name: "Save review" }).click()

    await drawer.getByText("Review saved and reference approved", { exact: false }).waitFor({ state: "visible" })
    assert.equal(state.reviewPayloads.length, 1)
    assert.equal(state.reviewPayloads[0].decision, "acceptable")
    assert.equal(state.reviewPayloads[0].approve_reference, true)
    assert.equal(state.reviewPayloads[0].reference_text, approvedReferenceText)

    await dialog.getByRole("button", { name: "Close" }).last().click()
    await dialog.waitFor({ state: "hidden" })
    await drawer.getByRole("button", { name: "Close" }).first().click()
    await drawer.waitFor({ state: "hidden" })

    await page.getByRole("tab", { name: "Datasets" }).click()
    await datasetItem.getByText("v2 · 1 cases").waitFor({ state: "visible" })
    await page.getByText("Version 2", { exact: true }).waitFor({ state: "visible" })
    await page.getByText("+1 more").waitFor({ state: "visible" })
    assert.ok(state.datasetDetailRequests > detailRequestsBeforeReview, "case details must be refetched after the version change")

    await page.getByRole("tab", { name: "Runs" }).click()
    await page.getByRole("button", { name: "Start run" }).click()
    const startDialog = page.getByRole("dialog", { name: "Start benchmark run" })
    await startDialog.waitFor({ state: "visible" })
    await startDialog.getByText("v2 · 1 cases", { exact: false }).waitFor({ state: "visible" })
    await startDialog.getByRole("button", { name: "Cancel" }).click()
    await startDialog.waitFor({ state: "hidden" })
  } finally {
    await context.close()
    await browser.close()
  }
})
