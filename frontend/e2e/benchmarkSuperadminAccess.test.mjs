import assert from "node:assert/strict"
import test from "node:test"
import { chromium } from "playwright"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"
const teamSlug = "async-avengers"
const ordinaryEmail = `admin+${teamSlug}@curlydots.com`

const isBenchmarkApi = (url) => /^\/api\/teams\/[^/]+\/benchmarks(?:\/|$)/.test(new URL(url).pathname)

const login = async (page, email) => {
  await page.goto(`${baseUrl}/login`, { waitUntil: "domcontentloaded" })
  await page.getByLabel("Email").fill(email)
  await page.locator("input[type='password']").first().fill("secret")
  await page.getByRole("button", { name: "Sign in" }).click()
  await page.waitForURL(/\/(?:dashboard|teams|t\/[^/]+\/projects)$/)
}

void test("an ordinary team admin cannot see, open or call benchmarks", async () => {
  const browser = await chromium.launch({ headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()
  const benchmarkRequests = []
  let blockedRunPosts = 0

  page.on("request", (request) => {
    if (isBenchmarkApi(request.url())) {
      benchmarkRequests.push(`${request.method()} ${request.url()}`)
    }
  })
  await page.route(/\/api\/teams\/[^/]+\/benchmarks\/runs(?:\?.*)?$/, async (route) => {
    if (route.request().method() === "POST") {
      blockedRunPosts += 1
      await route.abort()
      return
    }

    await route.continue()
  })

  try {
    const userResponse = page.waitForResponse(
      (response) => new URL(response.url()).pathname === "/api/user" && response.ok(),
    )
    await login(page, ordinaryEmail)
    const authenticatedUser = await userResponse
    const user = await authenticatedUser.json()
    const apiOrigin = new URL(authenticatedUser.url()).origin

    assert.equal(user.email, ordinaryEmail)
    assert.equal(user.is_superadmin, false, "the seeded team admin must not be a superadmin")

    await page.goto(`${baseUrl}/t/${teamSlug}/projects`, { waitUntil: "domcontentloaded" })
    const sidebar = page.getByRole("navigation", { name: "Main" })
    await sidebar.getByRole("link", { name: "Projects" }).waitFor()
    await sidebar.getByRole("link", { name: "Members" }).waitFor()
    assert.equal(await sidebar.getByRole("link", { name: "Benchmarks" }).count(), 0, "the sidebar must not offer benchmarks")

    await page.goto(`${baseUrl}/t/${teamSlug}/benchmarks`, { waitUntil: "domcontentloaded" })
    await page.waitForURL(/\/dashboard$/)
    assert.equal(await page.getByRole("heading", { name: "Translation benchmarks" }).count(), 0)

    assert.deepEqual(benchmarkRequests, [], "no benchmark API request may be sent for an ordinary user")

    const benchmarkApi = `${apiOrigin}/api/teams/${teamSlug}/benchmarks`
    const statuses = await page.evaluate(
      async (urls) =>
        Promise.all(
          urls.map(async (url) => {
            const response = await fetch(url, { credentials: "include", headers: { Accept: "application/json" } })
            return response.status
          }),
        ),
      [
        `${benchmarkApi}/setup`,
        `${benchmarkApi}/datasets`,
        `${benchmarkApi}/pipelines`,
        `${benchmarkApi}/runs`,
        `${benchmarkApi}/runs/compare?runs[]=a&runs[]=b`,
      ],
    )
    assert.deepEqual(statuses, [403, 403, 403, 403, 403], "the API must forbid benchmarks for ordinary users")

    assert.equal(blockedRunPosts, 0, "no benchmark run may be started")
  } finally {
    await context.close()
    await browser.close()
  }
})
