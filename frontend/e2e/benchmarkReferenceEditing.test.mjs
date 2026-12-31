import assert from "node:assert/strict"
import test from "node:test"
import { chromium } from "playwright"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"
const teamApiPath = "/api/teams/async-avengers/benchmarks"
const datasetId = "reference-edit-fixture-dataset"
const datasetName = "Reference edit fixture dataset"

const reference = (id, text, status = "unverified") => ({
  id,
  text,
  status,
  origin: status === "human_verified" ? "review_approved" : "authored",
  provenance: "E2E fixture",
  added_in_version: 1,
  approved_by_user_id: null,
  approved_by_name: status === "human_verified" ? "Fixture Reviewer" : null,
  approved_at: null,
  source_result_id: null,
})

const fixtureCase = (id, sourceText, references) => ({
  id,
  external_id: id,
  direction: "en-de",
  source_language: "en",
  target_language: "de",
  formality: null,
  domain: "ui",
  split: "test",
  source_text: sourceText,
  instructions: null,
  context: null,
  code_context: null,
  references,
  metadata: null,
  added_in_version: 1,
})

/**
 * In-memory dataset behind mocked endpoints. No reference in the preview database is
 * changed and run creation is blocked.
 */
const casesPerPage = 50

const fillerCases = Array.from({ length: casesPerPage }, (_entry, index) => {
  const number = String(index + 1).padStart(2, "0")
  return fixtureCase(`filler-case-${number}`, `Filler source ${number}`, [
    reference(`filler-ref-${number}`, `Filler Referenz ${number}`),
  ])
})

const maxReferences = 10

const createState = () => ({
  version: 1,
  detailPages: [],
  cases: [
    ...fillerCases,
    {
      ...fixtureCase("edit-case-1", "Delete project", [
        reference("ref-wrong", "Projekt loeschen falsch", "human_verified"),
        reference("ref-good", "Projekt entfernen"),
      ]),
      formality: "informal",
      instructions: "Keep it short for a destructive button.",
      context: "Confirmation dialog in the project settings.",
      code_context: "<Button label={t('project.delete')} severity=\"danger\" />",
      metadata: { screen: "project-settings", max_length: 24 },
    },
    fixtureCase("edit-case-2", "Save changes", [reference("ref-only", "Änderungen speichern")]),
    fixtureCase(
      "edit-case-full",
      `Long onboarding paragraph. ${"Every alternative must stay readable without truncation. ".repeat(12)}`,
      Array.from({ length: maxReferences }, (_entry, index) =>
        reference(`full-ref-${index + 1}`, `Alternative Nummer ${index + 1}: ${"ausführlicher Text ".repeat(8)}`),
      ),
    ),
  ],
  mutations: [],
  blockedRunPosts: 0,
  rejectNextEditAsStale: false,
  addedCount: 0,
})

const totalCases = 53

const datasetSummary = (state) => {
  const references = state.cases.flatMap((item) => item.references)
  const verified = references.filter((item) => item.status === "human_verified").length

  return {
    id: datasetId,
    name: datasetName,
    description: null,
    version: state.version,
    source_url: null,
    license: null,
    provenance: "E2E fixture",
    case_count: state.cases.length,
    directions: { "en-de": state.cases.length },
    splits: { test: state.cases.length },
    domains: ["ui"],
    reference_status: verified > 0 ? "mixed" : "unverified",
    reference_counts: { unverified: references.length - verified, human_verified: verified },
    changelog: [{ version: state.version, change: "fixture", summary: "Fixture state.", user_id: null, user_name: null, at: "2026-11-01T10:00:00+00:00" }],
    created_at: "2026-11-01T10:00:00+00:00",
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

const handleReferenceAdd = async (route, state, benchmarkCase) => {
  const text = String(route.request().postDataJSON()?.text ?? "").trim()
  const rejection = (message) => corsJson(route, 422, { message, errors: { text: [message] } })

  if (text === "") {
    await rejection("Reference text cannot be empty.")
    return
  }
  if (benchmarkCase.references.length >= maxReferences) {
    await rejection(`A case can have at most ${maxReferences} references.`)
    return
  }
  if (benchmarkCase.references.some((item) => item.text.trim() === text)) {
    await rejection("Another reference of this case already has this text.")
    return
  }

  state.addedCount += 1
  state.version += 1
  benchmarkCase.references = [
    ...benchmarkCase.references,
    {
      ...reference(`added-ref-${state.addedCount}`, text),
      origin: "manual",
      provenance: "Entered manually by Local CurlyDots Dev.",
      added_in_version: state.version,
    },
  ]
  await corsJson(route, 201, { data: benchmarkCase, message: "Reference added." })
}

const handleReferenceMutation = async (route, state) => {
  const method = route.request().method()
  const { pathname } = new URL(route.request().url())
  const pattern = /\/cases\/(?<caseId>[^/]+)\/references(?:\/(?<referenceId>[^/]+)(?<verifySuffix>\/verify)?)?$/
  const { caseId, referenceId, verifySuffix } = pattern.exec(pathname)?.groups ?? {}
  const benchmarkCase = state.cases.find((item) => item.id === caseId)
  const body = route.request().postDataJSON() ?? {}

  if (!referenceId) {
    state.mutations.push({ method: "ADD", caseId, referenceId: null, body })
    if (!benchmarkCase || method !== "POST") {
      await corsJson(route, 404, { message: "Case not found." })
      return
    }

    await handleReferenceAdd(route, state, benchmarkCase)
    return
  }

  const index = benchmarkCase?.references.findIndex((item) => item.id === referenceId) ?? -1
  state.mutations.push({ method: verifySuffix ? "VERIFY" : method, caseId, referenceId, body })

  if (!benchmarkCase || index === -1) {
    await corsJson(route, 404, { message: "Reference not found for this case." })
    return
  }

  if (state.rejectNextEditAsStale || body.expected_text !== benchmarkCase.references[index].text) {
    state.rejectNextEditAsStale = false
    const message = "This reference was changed by someone else. Reload the case and try again."
    await corsJson(route, 422, { message, errors: { expected_text: [message] } })
    return
  }

  if (verifySuffix) {
    benchmarkCase.references[index] = {
      ...benchmarkCase.references[index],
      status: "human_verified",
      approved_by_name: "Local CurlyDots Dev",
    }
  } else if (method === "PUT") {
    benchmarkCase.references[index] = {
      ...benchmarkCase.references[index],
      text: body.text,
      status: "unverified",
      origin: "manual_edit",
      provenance: "Manually edited by Local CurlyDots Dev; awaiting human verification.",
      approved_by_name: null,
    }
  } else {
    benchmarkCase.references = benchmarkCase.references.filter((item) => item.id !== referenceId)
  }

  state.version += 1
  await corsJson(route, 200, { data: benchmarkCase, message: verifySuffix ? "Reference marked as human-verified." : "Reference saved." })
}

const installFixtures = async (page, state) => {
  await page.route(new RegExp(`${teamApiPath}/runs(\\?.*)?$`), async (route) => {
    if (route.request().method() === "POST") {
      state.blockedRunPosts += 1
      await route.abort()
      return
    }

    await route.continue()
  })

  await page.route(new RegExp(`${teamApiPath}/datasets(\\?.*)?$`), async (route) => {
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    const response = await route.fetch()
    const body = await response.json()
    await route.fulfill({ response, json: { ...body, data: [datasetSummary(state), ...body.data] } })
  })

  await page.route(new RegExp(`${teamApiPath}/datasets/${datasetId}(\\?.*)?$`), async (route) => {
    if (route.request().method() !== "GET") {
      await route.continue()
      return
    }

    const { searchParams } = new URL(route.request().url())
    const pageNumber = Number(searchParams.get("page") ?? "1")
    const direction = searchParams.get("direction")
    const visibleCases = direction ? state.cases.filter((item) => item.direction === direction) : state.cases
    state.detailPages.push(pageNumber)

    await corsJson(route, 200, {
      data: {
        dataset: datasetSummary(state),
        cases: visibleCases.slice((pageNumber - 1) * casesPerPage, pageNumber * casesPerPage),
        pagination: {
          current_page: pageNumber,
          last_page: Math.max(1, Math.ceil(visibleCases.length / casesPerPage)),
          per_page: casesPerPage,
          total: visibleCases.length,
        },
      },
      message: null,
    })
  })

  await page.route(new RegExp(`${teamApiPath}/datasets/${datasetId}/cases/[^/]+/references(/[^/?]+(/verify)?)?$`), async (route) => {
    if (!["PUT", "DELETE", "POST"].includes(route.request().method())) {
      await route.continue()
      return
    }

    await handleReferenceMutation(route, state)
  })
}

const login = async (page) => {
  await page.goto(`${baseUrl}/login`, { waitUntil: "domcontentloaded" })
  await page.getByLabel("Email").fill("local@curlydots.com")
  await page.locator("input[type='password']").first().fill("secret")
  await page.getByRole("button", { name: "Sign in" }).click()
  await page.waitForURL(/\/(?:dashboard|teams|t\/[^/]+\/projects)$/)
}

const mobileViewport = { width: 390, height: 844 }

const openDatasetPageTwo = async (page, state) => {
  await installFixtures(page, state)
  await login(page)
  await page.goto(`${baseUrl}/t/async-avengers/benchmarks`, { waitUntil: "domcontentloaded" })
  await page.getByRole("heading", { name: "Translation benchmarks" }).waitFor({ state: "visible" })

  const datasetItem = page.locator(".dataset-item").filter({ hasText: datasetName })
  await datasetItem.click()
  await datasetItem.getByText(`v1 · ${totalCases} cases`).waitFor({ state: "visible" })

  const detailResponse = (pageNumber) =>
    page.waitForResponse((response) => {
      const url = new URL(response.url())
      return url.pathname.endsWith(`/datasets/${datasetId}`) && url.searchParams.get("page") === String(pageNumber)
    })
  const firstPageRow = page.getByRole("row").filter({ hasText: "filler-case-01" })

  await firstPageRow.waitFor({ state: "visible" })
  const pageTwoLoaded = detailResponse(2)
  await page.locator(".p-paginator-page", { hasText: /^2$/ }).click()
  await pageTwoLoaded

  return { datasetItem, detailResponse, firstPageRow }
}

const caseDialogFor = (page, externalId) => {
  const dialog = page.getByRole("dialog", { name: `Case ${externalId}` })

  return {
    dialog,
    alternative: (position) => dialog.getByRole("article", { name: `Alternative ${position}` }),
    editInput: (position) => dialog.getByLabel(`Edit alternative ${position} · German`),
    footerClose: dialog.locator(".p-dialog-footer").getByRole("button", { name: "Close" }),
  }
}

void test("a case opens in one modal where alternatives are added, edited, verified and removed without starting runs", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()
  const state = createState()

  try {
    const { datasetItem, detailResponse, firstPageRow } = await openDatasetPageTwo(page, state)
    const pageTwoRequestIndex = state.detailPages.length
    const currentPage = page.locator('.p-paginator-page[aria-current="page"]')
    const caseRow = page.getByRole("row").filter({ hasText: "edit-case-1" })
    const openButton = caseRow.getByRole("button", { name: "Open case edit-case-1" })
    const { dialog, alternative, editInput, footerClose } = caseDialogFor(page, "edit-case-1")
    const saveEdit = dialog.getByRole("button", { name: "Save", exact: true })
    const addButton = dialog.getByRole("button", { name: "Add alternative" })
    const addInput = dialog.getByLabel("New alternative · German")
    const saveAlternative = dialog.getByRole("button", { name: "Save alternative" })

    const assertStillOnPageTwo = async (reload) => {
      await reload
      await caseRow.waitFor({ state: "visible" })
      const pageNumber = await currentPage.textContent()
      assert.equal(pageNumber.trim(), "2", "the paginator must stay on page 2")
      assert.equal(await firstPageRow.count(), 0, "page 1 cases must not be shown")
      assert.equal(await dialog.isVisible(), true, "the case modal stays open after a change")
    }

    await openButton.focus()
    await page.keyboard.press("Enter")
    await dialog.waitFor({ state: "visible" })
    assert.equal(await page.getByRole("dialog").count(), 1, "opening a case shows exactly one modal")

    const caseDetails = [
      "Source · English",
      "Delete project",
      "Reference alternatives · German",
      "formality: informal",
      "Keep it short for a destructive button.",
      "Confirmation dialog in the project settings.",
      "screen",
      "project-settings",
      "max_length",
    ]
    await Promise.all(caseDetails.map((text) =>
      dialog.getByText(text, { exact: true }).first().waitFor({ state: "visible" }),
    ))
    await dialog.locator("pre").filter({ hasText: "t('project.delete')" }).waitFor({ state: "visible" })
    await alternative(1).getByText("Projekt loeschen falsch", { exact: true }).waitFor({ state: "visible" })
    await alternative(2).getByText("Projekt entfernen", { exact: true }).waitFor({ state: "visible" })

    await page.keyboard.press("Escape")
    await dialog.waitFor({ state: "hidden" })
    await caseRow.getByText("Delete project", { exact: true }).click()
    await dialog.waitFor({ state: "visible" })
    assert.equal(await page.getByRole("dialog").count(), 1)

    await alternative(1).getByRole("button", { name: "Edit" }).click()
    assert.equal(await editInput(1).inputValue(), "Projekt loeschen falsch", "the editor starts from the current text")
    await dialog.getByText("No changes yet.").waitFor({ state: "visible" })
    assert.equal(await saveEdit.isDisabled(), true)
    assert.equal(await addButton.isDisabled(), true, "only one editor may be active")
    await editInput(1).fill("Wird verworfen")
    await dialog.getByText("Saving a changed text removes the human verification.").waitFor({ state: "visible" })
    await alternative(1).getByRole("button", { name: "Cancel" }).click()
    await editInput(1).waitFor({ state: "detached" })
    assert.equal(state.mutations.length, 0, "cancel must not persist anything")
    await alternative(1).getByText("Projekt loeschen falsch", { exact: true }).waitFor({ state: "visible" })

    await alternative(1).getByRole("button", { name: "Edit" }).click()
    await editInput(1).fill("Entwurf ohne Speichern")
    await footerClose.click()
    await dialog.waitFor({ state: "hidden" })
    await openButton.click()
    await dialog.waitFor({ state: "visible" })
    assert.equal(await editInput(1).count(), 0, "closing the modal discards unsaved drafts")
    await alternative(1).getByText("Projekt loeschen falsch", { exact: true }).waitFor({ state: "visible" })
    assert.equal(state.mutations.length, 0, "closing must not autosave")

    await alternative(1).getByRole("button", { name: "Edit" }).click()
    await editInput(1).fill("Projekt entfernen")
    await dialog.getByText("Another reference of this case already has this text.").waitFor({ state: "visible" })
    assert.equal(await saveEdit.isDisabled(), true)

    await editInput(1).fill("  Projekt löschen  ")
    const reloadAfterEdit = detailResponse(2)
    await saveEdit.click()
    await editInput(1).waitFor({ state: "detached" })
    await assertStillOnPageTwo(reloadAfterEdit)

    assert.deepEqual(state.mutations[0], {
      method: "PUT",
      caseId: "edit-case-1",
      referenceId: "ref-wrong",
      body: { text: "Projekt löschen", expected_text: "Projekt loeschen falsch" },
    })
    await alternative(1).getByText("Awaiting human verification", { exact: false }).waitFor({ state: "visible" })
    await caseRow.getByText("Projekt löschen", { exact: true }).waitFor({ state: "visible" })
    await datasetItem.getByText(`v2 · ${totalCases} cases`).waitFor({ state: "visible" })
    await page.getByText("Version 2", { exact: true }).waitFor({ state: "visible" })

    const reloadAfterVerify = detailResponse(2)
    await alternative(1).getByRole("button", { name: "Mark verified" }).click()
    await assertStillOnPageTwo(reloadAfterVerify)
    await alternative(1).getByText("Verified by Local CurlyDots Dev", { exact: false }).waitFor({ state: "visible" })
    assert.deepEqual(state.mutations.at(-1), {
      method: "VERIFY",
      caseId: "edit-case-1",
      referenceId: "ref-wrong",
      body: { expected_text: "Projekt löschen" },
    }, "verification must send the text that was shown")
    await datasetItem.getByText(`v3 · ${totalCases} cases`).waitFor({ state: "visible" })

    state.rejectNextEditAsStale = true
    await alternative(2).getByRole("button", { name: "Edit" }).click()
    await editInput(2).fill("Projekt entfernen bitte")
    await saveEdit.click()
    await alternative(2).getByText("changed by someone else", { exact: false }).waitFor({ state: "visible" })
    assert.equal(await editInput(2).inputValue(), "Projekt entfernen bitte", "the draft survives a server error")
    await alternative(2).getByRole("button", { name: "Cancel" }).click()
    await alternative(2).getByText("Projekt entfernen", { exact: true }).waitFor({ state: "visible" })
    assert.equal(state.version, 3, "a stale edit must not change the dataset")

    const mutationsBeforeAdd = state.mutations.length
    await addButton.click()
    assert.equal(await addInput.inputValue(), "")
    assert.equal(await saveAlternative.isDisabled(), true, "a blank alternative cannot be saved")
    await addInput.fill(" Projekt entfernen ")
    await dialog.getByText("Another reference of this case already has this text.").waitFor({ state: "visible" })
    assert.equal(await saveAlternative.isDisabled(), true)
    await dialog.getByRole("button", { name: "Cancel" }).click()
    await addInput.waitFor({ state: "detached" })
    assert.equal(state.mutations.length, mutationsBeforeAdd, "cancelling an alternative must not persist anything")

    await addButton.click()
    assert.equal(await addInput.inputValue(), "", "a cancelled alternative draft is discarded")
    await addInput.fill("  Projekt verwerfen  ")
    const reloadAfterAdd = detailResponse(2)
    await saveAlternative.click()
    await addInput.waitFor({ state: "detached" })
    await assertStillOnPageTwo(reloadAfterAdd)

    assert.deepEqual(state.mutations.at(-1), {
      method: "ADD",
      caseId: "edit-case-1",
      referenceId: null,
      body: { text: "Projekt verwerfen" },
    })
    assert.equal(await dialog.getByRole("article").count(), 3, "all alternatives stay visible")
    await alternative(3).getByText("Projekt verwerfen", { exact: true }).waitFor({ state: "visible" })
    await alternative(3).getByText("Unverified", { exact: true }).waitFor({ state: "visible" })
    await alternative(1).getByText("Verified by Local CurlyDots Dev", { exact: false }).waitFor({ state: "visible" })
    await alternative(2).getByText("Projekt entfernen", { exact: true }).waitFor({ state: "visible" })
    await caseRow.getByText("+2 more", { exact: false }).waitFor({ state: "visible" })
    await datasetItem.getByText(`v4 · ${totalCases} cases`).waitFor({ state: "visible" })

    const mutationsAfterAdd = state.mutations.length
    const addedConfirmation = alternative(3).getByRole("group", { name: "Confirm removal" })
    await alternative(3).getByRole("button", { name: "Remove" }).click()
    await addedConfirmation.waitFor({ state: "visible" })
    await addedConfirmation.getByRole("button", { name: "Cancel" }).click()
    await addedConfirmation.waitFor({ state: "detached" })
    assert.equal(state.mutations.length, mutationsAfterAdd, "cancelling a removal must not persist anything")

    await alternative(3).getByRole("button", { name: "Remove" }).click()
    const reloadAfterAddedRemove = detailResponse(2)
    await addedConfirmation.getByRole("button", { name: "Confirm remove" }).click()
    await alternative(3).waitFor({ state: "detached" })
    await assertStillOnPageTwo(reloadAfterAddedRemove)
    assert.deepEqual(state.mutations.at(-1), {
      method: "DELETE",
      caseId: "edit-case-1",
      referenceId: "added-ref-1",
      body: { expected_text: "Projekt verwerfen" },
    })
    await datasetItem.getByText(`v5 · ${totalCases} cases`).waitFor({ state: "visible" })

    await alternative(2).getByRole("button", { name: "Remove" }).click()
    const reloadAfterRemove = detailResponse(2)
    await alternative(2).getByRole("button", { name: "Confirm remove" }).click()
    await dialog.getByText("Projekt entfernen", { exact: true }).waitFor({ state: "detached" })
    await assertStillOnPageTwo(reloadAfterRemove)

    assert.equal(state.mutations.at(-1).method, "DELETE")
    assert.equal(state.mutations.at(-1).body.expected_text, "Projekt entfernen")
    await datasetItem.getByText(`v6 · ${totalCases} cases`).waitFor({ state: "visible" })

    assert.equal(
      await alternative(1).getByRole("button", { name: "Remove" }).isDisabled(),
      true,
      "the last reference cannot be removed",
    )
    await dialog.getByText("The only reference cannot be removed; edit it instead.").waitFor({ state: "visible" })
    await footerClose.click()
    await dialog.waitFor({ state: "hidden" })

    const single = caseDialogFor(page, "edit-case-2")
    await page.getByRole("row").filter({ hasText: "edit-case-2" }).getByRole("button", { name: "Open case edit-case-2" }).click()
    await single.dialog.waitFor({ state: "visible" })
    assert.equal(await single.alternative(1).getByRole("button", { name: "Remove" }).isDisabled(), true)
    await page.keyboard.press("Escape")
    await single.dialog.waitFor({ state: "hidden" })

    const full = caseDialogFor(page, "edit-case-full")
    await page.getByRole("row").filter({ hasText: "edit-case-full" }).getByRole("button", { name: "Open case edit-case-full" }).click()
    await full.dialog.waitFor({ state: "visible" })
    assert.equal(await full.dialog.getByRole("article").count(), 10, "all ten alternatives are shown")
    await full.alternative(10).scrollIntoViewIfNeeded()
    await full.alternative(10).getByText("Alternative Nummer 10:", { exact: false }).waitFor({ state: "visible" })
    assert.equal(await full.dialog.getByRole("button", { name: "Add alternative" }).isDisabled(), true)
    await full.dialog.getByText("A case can have at most 10 references.", { exact: false }).waitFor({ state: "visible" })
    const targetPaneScrolls = await full.dialog
      .getByRole("region", { name: "Reference alternatives" })
      .evaluate((element) => element.scrollHeight > element.clientHeight && getComputedStyle(element).overflowY === "auto")
    assert.equal(targetPaneScrolls, true, "long alternative lists scroll inside their pane")
    await full.footerClose.click()
    await full.dialog.waitFor({ state: "hidden" })

    assert.ok(
      state.detailPages.slice(pageTwoRequestIndex).every((pageNumber) => pageNumber === 2),
      `reloads after edit, verify, add and remove must stay on page 2 (requested ${state.detailPages.slice(pageTwoRequestIndex).join(", ")})`,
    )

    const filteredFirstPage = detailResponse(1)
    await page.getByRole("combobox", { name: "Filter by direction" }).click()
    await page.getByRole("option", { name: "EN → DE" }).click()
    await filteredFirstPage
    await firstPageRow.waitFor({ state: "visible" })
    const pageNumber = await currentPage.textContent()
    assert.equal(pageNumber.trim(), "1", "changing a filter returns to page 1")

    assert.equal(state.blockedRunPosts, 0, "no benchmark run may be started")
    assert.ok(state.mutations.every((mutation) => ["PUT", "DELETE", "VERIFY", "ADD"].includes(mutation.method)))
  } finally {
    await context.close()
    await browser.close()
  }
})

void test("the case modal fits a 390px viewport without horizontal overflow", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()
  const state = createState()

  const assertFitsViewport = async (dialog) => {
    const layout = await dialog.evaluate((element) => {
      const content = element.querySelector(".p-dialog-content")
      const box = element.getBoundingClientRect()
      const buttons = [...element.querySelectorAll("button")].map((button) => button.getBoundingClientRect())

      return {
        left: box.left,
        right: box.right,
        dialogOverflow: element.scrollWidth - element.clientWidth,
        contentOverflow: content ? content.scrollWidth - content.clientWidth : 0,
        buttonsOutside: buttons.filter((rect) => rect.width > 0 && (rect.left < -1 || rect.right > window.innerWidth + 1)).length,
      }
    })

    assert.ok(layout.left >= -1 && layout.right <= mobileViewport.width + 1, `dialog spans ${layout.left}–${layout.right}`)
    assert.ok(layout.dialogOverflow <= 1, `dialog overflows horizontally by ${layout.dialogOverflow}px`)
    assert.ok(layout.contentOverflow <= 1, `dialog content overflows horizontally by ${layout.contentOverflow}px`)
    assert.equal(layout.buttonsOutside, 0, "no dialog control may be clipped horizontally")
  }

  try {
    await openDatasetPageTwo(page, state)
    await page.setViewportSize(mobileViewport)

    const full = caseDialogFor(page, "edit-case-full")
    await page.getByRole("button", { name: "Open case edit-case-full" }).click()
    await full.dialog.waitFor({ state: "visible" })
    await assertFitsViewport(full.dialog)

    const contentScrolls = await full.dialog
      .locator(".p-dialog-content")
      .evaluate((element) => element.scrollHeight > element.clientHeight)
    assert.equal(contentScrolls, true, "long cases scroll inside the modal")

    const closeBox = await full.footerClose.boundingBox()
    assert.ok(closeBox, "the footer Close button is rendered")
    assert.ok(closeBox.y >= 0 && closeBox.y + closeBox.height <= mobileViewport.height, "the footer Close button stays on screen")
    const footerBackground = await full.dialog
      .locator(".p-dialog-footer")
      .evaluate((element) => getComputedStyle(element).backgroundColor)
    assert.ok(!["transparent", "rgba(0, 0, 0, 0)"].includes(footerBackground), "the footer is opaque")

    await full.alternative(10).getByRole("button", { name: "Edit" }).click()
    await full.editInput(10).waitFor({ state: "visible" })
    const editorBox = await full.editInput(10).boundingBox()
    assert.ok(editorBox && editorBox.x >= 0 && editorBox.x + editorBox.width <= mobileViewport.width + 1, "the inline editor fits")
    await assertFitsViewport(full.dialog)
    await full.alternative(10).getByRole("button", { name: "Cancel" }).click()
    await full.footerClose.click()
    await full.dialog.waitFor({ state: "hidden" })

    const rich = caseDialogFor(page, "edit-case-1")
    await page.getByRole("button", { name: "Open case edit-case-1" }).click()
    await rich.dialog.waitFor({ state: "visible" })
    await rich.dialog.locator("pre").filter({ hasText: "t('project.delete')" }).waitFor({ state: "visible" })
    await assertFitsViewport(rich.dialog)
    await page.keyboard.press("Escape")
    await rich.dialog.waitFor({ state: "hidden" })

    assert.equal(state.mutations.length, 0, "the mobile check must not change references")
    assert.equal(state.blockedRunPosts, 0, "no benchmark run may be started")
  } finally {
    await context.close()
    await browser.close()
  }
})
