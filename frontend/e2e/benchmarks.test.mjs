import assert from "node:assert/strict"
import test from "node:test"
import { chromium } from "playwright"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"
const benchmarksUrl = `${baseUrl}/t/async-avengers/benchmarks`
const mobileViewport = { width: 390, height: 844 }

const login = async (page) => {
  await page.goto(`${baseUrl}/login`, { waitUntil: "domcontentloaded" })
  await page.getByLabel("Email").fill("local@curlydots.com")
  await page.locator("input[type='password']").first().fill("secret")
  await page.getByRole("button", { name: "Sign in" }).click()
  await page.waitForURL(/\/(?:dashboard|teams|t\/[^/]+\/projects)$/)
}

const openBenchmarks = async (page) => {
  await page.goto(benchmarksUrl, { waitUntil: "domcontentloaded" })
  await page.getByRole("heading", { name: "Translation benchmarks" }).waitFor({ state: "visible" })
  await page.getByRole("tab", { name: "Datasets" }).waitFor({ state: "visible" })
}

const blockingMasks = async (page) =>
  page.evaluate(() => {
    const masks = [...document.querySelectorAll(".p-drawer-mask, .p-overlay-mask")]
    const emptyActiveMasks = masks.filter(
      (mask) => mask.childElementCount === 0 && getComputedStyle(mask).pointerEvents !== "none",
    ).length
    const centerElement = document.elementFromPoint(globalThis.innerWidth / 2, globalThis.innerHeight / 2)

    return {
      emptyActiveMasks,
      centerCovered: Boolean(centerElement?.closest(".p-drawer-mask, .p-overlay-mask")),
    }
  })

const assertPageIsInteractive = async (page) => {
  try {
    await page.waitForFunction(
      () => {
        const masks = [...document.querySelectorAll(".p-drawer-mask, .p-overlay-mask")]
        const hasEmptyActiveMask = masks.some(
          (mask) => mask.childElementCount === 0 && getComputedStyle(mask).pointerEvents !== "none",
        )
        const centerElement = document.elementFromPoint(globalThis.innerWidth / 2, globalThis.innerHeight / 2)

        return !hasEmptyActiveMask && !centerElement?.closest(".p-drawer-mask, .p-overlay-mask")
      },
      null,
      { timeout: 3000 },
    )
  } catch {
    // Fall through to the assertions below, which report what is still blocking.
  }

  const masks = await blockingMasks(page)
  assert.equal(masks.emptyActiveMasks, 0, "expected no empty overlay mask")
  assert.equal(masks.centerCovered, false, "expected the page center to be clickable")
}

const assertImportDialogOpensAndCloses = async (page) => {
  await page.getByRole("button", { name: "Import JSON / JSONL" }).click()
  const dialog = page.getByRole("dialog", { name: "Import benchmark cases" })
  await dialog.waitFor({ state: "visible" })
  await dialog.getByRole("button", { name: "Cancel" }).click()
  await dialog.waitFor({ state: "hidden" })
  await assertPageIsInteractive(page)
}

void test("benchmarks page is usable on a fresh mobile viewport", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: mobileViewport })
  const page = await context.newPage()

  try {
    await login(page)
    await openBenchmarks(page)
    await assertPageIsInteractive(page)

    await page.getByRole("tab", { name: "Pipelines" }).click()
    await page.getByRole("button", { name: /^New: / }).first().waitFor({ state: "visible" })
    await page.getByRole("tab", { name: "Datasets" }).click()

    await assertImportDialogOpensAndCloses(page)

    const menuButton = page.getByRole("button", { name: "Toggle menu" })
    const closeMenuButton = page.getByRole("button", { name: "Close menu" })

    await menuButton.click()
    await closeMenuButton.waitFor({ state: "visible" })
    await closeMenuButton.click()
    await closeMenuButton.waitFor({ state: "hidden" })
    await menuButton.waitFor({ state: "visible" })
    await assertPageIsInteractive(page)

    await menuButton.click()
    await closeMenuButton.waitFor({ state: "visible" })
    await page.mouse.click(mobileViewport.width - 20, mobileViewport.height / 2)
    await closeMenuButton.waitFor({ state: "hidden" })
    await menuButton.waitFor({ state: "visible" })
    await assertPageIsInteractive(page)

    await page.getByRole("tab", { name: "Runs" }).click()
    await page.getByRole("button", { name: "Start run" }).waitFor({ state: "visible" })
  } finally {
    await context.close()
    await browser.close()
  }
})

void test("resizing from desktop to mobile leaves no blocking sidebar mask", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()

  try {
    await login(page)
    await openBenchmarks(page)
    assert.equal(await page.getByRole("button", { name: "Toggle menu" }).count(), 0)
    await assertPageIsInteractive(page)

    await page.setViewportSize(mobileViewport)
    await page.getByRole("button", { name: "Toggle menu" }).waitFor({ state: "visible" })
    await assertPageIsInteractive(page)

    await assertImportDialogOpensAndCloses(page)

    await page.setViewportSize({ width: 1280, height: 900 })
    await page.getByRole("button", { name: "Toggle menu" }).waitFor({ state: "hidden" })
    await assertPageIsInteractive(page)
    await assertImportDialogOpensAndCloses(page)
  } finally {
    await context.close()
    await browser.close()
  }
})
