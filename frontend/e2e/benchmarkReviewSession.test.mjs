import assert from "node:assert/strict"
import test from "node:test"
import { chromium } from "playwright"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"
const teamApiPath = "/api/teams/async-avengers/benchmarks"
const runId = "review-session-fixture-run"
const datasetName = "Review session fixture dataset"

const outcome = {
  counts: { acceptable: 2, minor: 0, major: 0, critical: 0, needs_context: 0, unjudged: 0 },
  acceptable_rate: 1,
  major_or_critical_rate: 0,
}

const fixtureRun = (state) => ({
  id: runId,
  status: "completed",
  split: "test",
  direction: "en-de",
  max_cases: 2,
  case_count: 2,
  dataset: { id: "review-session-dataset", name: datasetName, version: 1, still_exists: true },
  pipeline: {
    id: "review-session-pipeline",
    name: "Review session pipeline",
    version: 1,
    stages: [
      {
        role: "translate",
        provider: "openai",
        model: "fixture-translator",
        instructions: null,
        input_price_per_million: null,
        output_price_per_million: null,
      },
    ],
  },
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
    total: 2,
    finished: 2,
    status_counts: { pending: 0, processing: 0, completed: 2, failed: 0, cancelled: 0 },
    execution_failures: 0,
    judge_failures: 0,
    reviewed: state.reviews.size,
    auto: outcome,
    effective: outcome,
    by_direction: { "en-de": { total: 2, effective: outcome } },
    usage: {
      pipeline_prompt_tokens: 20,
      pipeline_completion_tokens: 10,
      judge_prompt_tokens: 40,
      judge_completion_tokens: 10,
      pipeline_cost: null,
      judge_cost: null,
      avg_pipeline_latency_ms: 100,
      avg_judge_latency_ms: 100,
    },
  },
})

const results = {
  caseA: { id: "session-result-a", externalId: "session-case-a", source: "Delete the project.", candidate: "Projekt A löschen." },
  caseB: { id: "session-result-b", externalId: "session-case-b", source: "Archive the project.", candidate: "Projekt B archivieren." },
}

const fixtureResult = (state, entry, position) => {
  const review = state.reviews.get(entry.id) ?? null

  return {
    id: entry.id,
    position,
    direction: "en-de",
    status: "completed",
    failure_stage: null,
    error_message: null,
    case: {
      case_id: `${entry.id}-case`,
      external_id: entry.externalId,
      source_language: "en",
      target_language: "de",
      formality: null,
      domain: "ui",
      split: "test",
      source_text: entry.source,
      instructions: null,
      context: null,
      code_context: null,
      references: [],
      metadata: null,
    },
    case_still_exists: true,
    final_translation: entry.candidate,
    stages: [],
    judge: { verdict: "acceptable", rationale: "Fixture rationale.", errors: [], error: null, raw: null, usage: null, cost_unknown_reason: null },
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
    human_verdict: review?.decision ?? null,
    human_reviews: review ? [review] : [],
    reviewed_at: review ? "2026-11-01T11:00:00+00:00" : null,
    is_reviewed: review !== null,
    effective_verdict: review?.decision ?? "acceptable",
  }
}

const corsJson = async (route, status, json) => {
  const requestHeaders = await route.request().allHeaders()
  const origin = requestHeaders.origin ?? new URL(baseUrl).origin

  await route.fulfill({
    status,
    headers: { "access-control-allow-origin": origin, "access-control-allow-credentials": "true" },
    json,
  })
}

/**
 * The run, its results and every review write are mocked in memory. The review of
 * case A is held until the test releases it; no review reaches the preview database.
 */
const installFixtures = async (page, state) => {
  await page.route(new RegExp(`${teamApiPath}/runs(\\?.*)?$`), async (route) => {
    if (route.request().method() === "POST") {
      state.blockedRunPosts += 1
      await route.abort()
      return
    }
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    const response = await route.fetch()
    const body = await response.json()
    await route.fulfill({ response, json: { ...body, data: [fixtureRun(state), ...body.data] } })
  })

  await page.route(new RegExp(`${teamApiPath}/runs/${runId}(\\?.*)?$`), async (route) => {
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    await corsJson(route, 200, {
      data: { run: fixtureRun(state), results: [fixtureResult(state, results.caseA, 1), fixtureResult(state, results.caseB, 2)] },
      message: null,
    })
  })

  await page.route(new RegExp(`${teamApiPath}/runs/${runId}/results/[^/]+/reviews$`), async (route) => {
    if (route.request().method() !== "POST") {
      await route.continue()
      return
    }

    const resultId = new URL(route.request().url()).pathname.split("/").at(-2)
    const payload = route.request().postDataJSON()
    state.reviewPayloads.push({ resultId, payload })

    if (resultId === results.caseA.id) {
      state.reviewAReceived.resolve()
      await state.releaseA.promise
    }

    state.reviews.set(resultId, {
      id: `${resultId}-review`,
      decision: payload.decision,
      preference_only: payload.preference_only,
      notes: payload.notes,
      reviewer_id: null,
      reviewer_name: "Local CurlyDots Dev",
      created_at: "2026-11-01T11:00:00+00:00",
      approved_reference: null,
    })
    const entry = resultId === results.caseA.id ? results.caseA : results.caseB
    await corsJson(route, 201, {
      data: fixtureResult(state, entry, resultId === results.caseA.id ? 1 : 2),
      message: `Review for ${entry.externalId} saved.`,
    })
  })
}

const login = async (page) => {
  await page.goto(`${baseUrl}/login`, { waitUntil: "domcontentloaded" })
  await page.getByLabel("Email").fill("local@curlydots.com")
  await page.locator("input[type='password']").first().fill("secret")
  await page.getByRole("button", { name: "Sign in" }).click()
  await page.waitForURL(/\/(?:dashboard|teams|t\/[^/]+\/projects)$/)
}

void test("a late review response for case A never overwrites the open draft of case B", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()
  const state = {
    reviews: new Map(),
    reviewPayloads: [],
    blockedRunPosts: 0,
    reviewAReceived: Promise.withResolvers(),
    releaseA: Promise.withResolvers(),
  }

  try {
    await installFixtures(page, state)
    await login(page)
    await page.goto(`${baseUrl}/t/async-avengers/benchmarks`, { waitUntil: "domcontentloaded" })
    await page.getByRole("heading", { name: "Translation benchmarks" }).waitFor({ state: "visible" })
    await page.getByRole("tab", { name: "Runs" }).click()
    await page.getByRole("row").filter({ hasText: datasetName }).getByText(datasetName).click()

    const drawer = page.locator(".run-drawer")
    const dialogA = page.getByRole("dialog", { name: "Case session-case-a" })
    const dialogB = page.getByRole("dialog", { name: "Case session-case-b" })

    await drawer.getByRole("button", { name: "Review case session-case-a" }).click()
    await dialogA.waitFor({ state: "visible" })
    await dialogA.getByRole("button", { name: "Acceptable", exact: true }).click()
    await dialogA.getByLabel("Review notes").fill("Notes for A")
    await dialogA.getByRole("button", { name: "Save review" }).click()
    await state.reviewAReceived.promise

    await dialogA.getByRole("button", { name: "Close" }).last().click()
    await dialogA.waitFor({ state: "hidden" })

    await drawer.getByRole("button", { name: "Review case session-case-b" }).click()
    await dialogB.waitFor({ state: "visible" })
    const saveB = dialogB.getByRole("button", { name: "Save review" })
    const notesB = dialogB.getByLabel("Review notes")
    assert.equal(await notesB.inputValue(), "", "case B starts with its own empty draft")
    assert.equal(await saveB.isDisabled(), true, "no rating is preselected for case B")

    const acceptableB = dialogB.getByRole("button", { name: "Acceptable", exact: true })
    await acceptableB.click()
    await notesB.fill("Notes for B")
    await dialogB.locator("#review-approve").check()
    const referenceB = dialogB.getByLabel("Reference text")
    await referenceB.fill("Korrigierte Referenz für B")
    assert.equal(await saveB.isDisabled(), false, "case B is not blocked by the pending save of case A")

    state.releaseA.resolve()
    await drawer.getByText("Review for session-case-a saved.").waitFor({ state: "visible" })
    await drawer
      .getByRole("button", { name: "Review case session-case-a" })
      .filter({ hasText: "Details" })
      .waitFor({ state: "visible" })

    assert.equal(await dialogB.isVisible(), true, "the late response must not switch or close the open case")
    assert.equal(await dialogA.count(), 0, "case A must not be reopened")
    assert.equal(await notesB.inputValue(), "Notes for B")
    assert.equal(await referenceB.inputValue(), "Korrigierte Referenz für B")
    assert.equal(await acceptableB.getAttribute("aria-pressed"), "true")
    assert.equal(await dialogB.locator("#review-approve").isChecked(), true)
    assert.equal(await saveB.isDisabled(), false, "case B stays savable after case A finished")

    assert.equal(state.reviewPayloads.length, 1, "only case A was submitted so far")
    assert.equal(state.reviewPayloads[0].resultId, results.caseA.id)
    assert.equal(state.reviewPayloads[0].payload.notes, "Notes for A")

    await saveB.click()
    await drawer.getByText("Review for session-case-b saved.").waitFor({ state: "visible" })
    assert.equal(state.reviewPayloads.length, 2)
    assert.deepEqual(
      {
        resultId: state.reviewPayloads[1].resultId,
        decision: state.reviewPayloads[1].payload.decision,
        notes: state.reviewPayloads[1].payload.notes,
        approve: state.reviewPayloads[1].payload.approve_reference,
        text: state.reviewPayloads[1].payload.reference_text,
      },
      {
        resultId: results.caseB.id,
        decision: "acceptable",
        notes: "Notes for B",
        approve: true,
        text: "Korrigierte Referenz für B",
      },
      "case B is saved with its own draft, never with the candidate of case A",
    )

    await dialogB.getByRole("button", { name: "Close" }).last().click()
    await dialogB.waitFor({ state: "hidden" })
    assert.equal(state.blockedRunPosts, 0, "no benchmark run may be started")
  } finally {
    state.releaseA.resolve()
    await context.close()
    await browser.close()
  }
})
