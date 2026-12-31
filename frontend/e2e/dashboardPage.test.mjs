import { chromium } from "playwright"

import assert from "node:assert/strict"
import test from "node:test"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"

void test("dashboard route renders cards and chart area without redirecting to projects", async () => {
  const browser = await chromium.launch({
    headless: true,
  })
  const context = await browser.newContext()
  const page = await context.newPage()

  try {
    await page.goto(`${baseUrl}/login`, {
      waitUntil: "domcontentloaded",
    })

    await page.getByLabel("Email").fill("local@curlydots.com")
    await page.locator("input[type='password']").first().fill("secret")
    await page
      .getByRole("button", {
        name: "Sign in",
      })
      .click()

    await page.waitForURL(/\/(?:dashboard|teams|t\/[^/]+\/projects)$/)

    const dashboardResponsePromise = page.waitForResponse(
      (response) => response.url().includes("/api/dashboard") && response.request().method() === "GET",
    )

    await page.goto(`${baseUrl}/dashboard`, {
      waitUntil: "domcontentloaded",
    })
    await page.waitForURL(/\/dashboard$/)

    const dashboardResponse = await dashboardResponsePromise
    assert.equal(dashboardResponse.status(), 200)

    await page.getByRole("heading", { name: "Dashboard" }).waitFor()
    await page.getByRole("heading", { name: "Projects", exact: true }).waitFor()
    await page.getByRole("heading", { name: "14-day activity" }).waitFor()

    const { projects, chart } = await dashboardResponse.json()
    const needsSetup = projects.filter((project) => project.needs_setup_issues.length > 0)
    const setup = page.locator("section.setup")
    assert.equal(await setup.count(), needsSetup.length > 0 ? 1 : 0)
    assert.equal(await setup.locator(".setup-row").count(), needsSetup.length)
    const names = await setup.locator(".setup-row strong").allTextContents()
    assert.deepEqual(names, needsSetup.map((project) => project.project_name))
    const issues = needsSetup.flatMap((project) => project.needs_setup_issues)
    assert.equal(await setup.locator("li").count(), issues.length)

    const hasActivity = chart.series.some((series) => series.values.some((value) => value > 0))
    const activity = hasActivity
      ? page.locator(".activity canvas")
      : page.getByText("No translation activity in the last 14 days.")
    await activity.waitFor()
  } finally {
    await context.close()
    await browser.close()
  }
})
