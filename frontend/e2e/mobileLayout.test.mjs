import { chromium, devices } from "playwright"

import assert from "node:assert/strict"
import test from "node:test"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"
const project = "/t/async-avengers/p/edge-functioneers"
const pages = [
  "/dashboard",
  "/teams",
  "/settings/api-tokens",
  "/settings/profile",
  "/admin/ai-usage",
  "/cli/pair?code=WMWMWMWMWMWM",
  "/t/async-avengers/projects",
  "/t/async-avengers/members",
  "/t/async-avengers/usage",
  "/t/async-avengers/logs",
  "/t/async-avengers/billing",
  "/t/async-avengers/settings",
  "/t/async-avengers/settings?section=ai-key",
  "/t/async-avengers/benchmarks",
  `${project}/translations`,
  `${project}/questions`,
  `${project}/glossary`,
  `${project}/settings`,
]

/** What a phone user would notice: content past the screen edge, and fields that make iOS Safari zoom in on focus. */
const findProblems = () => {
  const width = document.documentElement.clientWidth
  const scrollers = [document.documentElement, document.querySelector(".app-content")]
  const tables = [...document.querySelectorAll(".translations-table .p-datatable-table-container, .table-wrap")]
  const code = document.querySelector(".code-value")
  return [
    ...[...scrollers, ...tables, code]
      .filter((element) => element && element.scrollWidth > element.clientWidth)
      .map(
        (element) => `${element.className || element.tagName} is ${element.scrollWidth}px wide on a ${width}px screen`,
      ),
    ...[...document.querySelectorAll(".p-inputtext, .p-textarea")]
      .filter((field) => Number.parseFloat(getComputedStyle(field).fontSize) < 16)
      .map((field) => `${field.id || field.className} has text under 16px`),
  ]
}

void test("app pages fit a 320px phone", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ ...devices["Pixel 7"], viewport: { width: 320, height: 640 } })
  const page = await context.newPage()

  try {
    await page.goto(`${baseUrl}/login`)
    await page.getByLabel("Email").fill("local@curlydots.com")
    assert.deepEqual(await page.evaluate(findProblems), [], "/login")
    await page.locator("input[type='password']").first().fill("secret")
    await page.getByRole("button", { name: "Sign in" }).tap()
    await page.waitForURL(/\/(?:dashboard|teams|t\/[^/]+\/projects)$/)

    // oxlint-disable no-await-in-loop -- One page visits the paths in turn
    for (const path of pages) {
      await page.goto(`${baseUrl}${path}`)
      await page.waitForLoadState("networkidle")
      assert.equal(new URL(page.url()).pathname, new URL(path, baseUrl).pathname)
      await page.locator("h1, .code-value").first().waitFor()
      assert.equal(await page.locator(".page-state").count(), 0, `${path} did not load`)
      assert.deepEqual(await page.evaluate(findProblems), [], path)
    }
    // oxlint-enable no-await-in-loop

    await page.goto(`${baseUrl}${project}/translations`)
    const key = await page.locator("tbody .key-cell").first().boundingBox()
    const checkbox = await page.locator("tbody .p-checkbox-input").first().boundingBox()
    assert.ok(checkbox.x + checkbox.width < key.x, "the checkbox sits left of its key")
    assert.ok(
      checkbox.y < key.y + key.height && key.y < checkbox.y + checkbox.height,
      "the checkbox sits on the same line as its key",
    )
  } finally {
    await browser.close()
  }
})
