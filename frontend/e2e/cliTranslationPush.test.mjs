import { chromium } from "playwright"

import assert from "node:assert/strict"
import { execFile } from "node:child_process"
import { randomUUID } from "node:crypto"
import { mkdir, mkdtemp, rm, writeFile } from "node:fs/promises"
import { tmpdir } from "node:os"
import { join } from "node:path"
import test from "node:test"
import { promisify } from "node:util"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"
const apiBaseUrl = process.env.E2E_API_BASE_URL
const cliRepository = process.env.CURLYDOTS_CLI_REPO
const cliApiBaseUrl = process.env.E2E_CLI_API_BASE_URL ?? apiBaseUrl
const execute = promisify(execFile)

void test("CLI uploads can be viewed, edited and reloaded in the translations UI", {
  skip: !apiBaseUrl || !cliRepository,
  timeout: 60_000,
}, async () => {
  const apiUrl = new URL(apiBaseUrl)
  const isOrbPortal = process.env.AMP_ORB === "1"
    && apiUrl.hostname.endsWith(".onamp.dev")
    && apiUrl.origin === new URL(baseUrl).origin
  assert.ok(["localhost", "127.0.0.1"].includes(apiUrl.hostname) || isOrbPortal)
  assert.ok(["localhost", "127.0.0.1"].includes(new URL(cliApiBaseUrl).hostname) || cliApiBaseUrl === apiBaseUrl)
  const browser = await chromium.launch({
    headless: true,
    channel: process.env.PLAYWRIGHT_CHROMIUM_CHANNEL,
    executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
  })
  const page = await browser.newPage()
  const directory = await mkdtemp(join(tmpdir(), "curlydots-cli-ui-"))
  const suffix = randomUUID().replaceAll("-", "")
  const fileName = `cli_review_${suffix}`
  const key = `${fileName}.title`
  const sourceValue = "A translation uploaded by the CLI"
  const editedValue = "A translation edited in the UI"
  let tokenId

  try {
    if (isOrbPortal) {
      const { stdout } = await execute("amp", ["portal", "login-url", `${baseUrl}/login`], { timeout: 30_000 })
      await page.goto(stdout.trim())
    }
    await page.goto(`${baseUrl}/login`)
    await page.getByLabel("Email").fill("local@curlydots.com")
    await page.locator("input[type='password']").first().fill("secret")
    await page.getByRole("button", { name: "Sign in", exact: true }).click()
    await page.waitForURL(/\/dashboard$/)

    const headers = { Origin: baseUrl }
    const teamsResponse = await page.request.get(`${apiBaseUrl}/api/teams`, { headers })
    assert.equal(teamsResponse.status(), 200)
    const { data: teams } = await teamsResponse.json()
    const team = teams.find((item) => item.slug === "async-avengers")
    assert.ok(team)
    const projectsResponse = await page.request.get(`${apiBaseUrl}/api/teams/${team.slug}/projects`, { headers })
    const { data: projects } = await projectsResponse.json()
    const project = projects.find((item) => item.slug === "cache-cowboys")
    assert.ok(project)

    await page.goto(`${baseUrl}/settings/api-tokens`)
    await page.getByRole("button", { name: "Create Token", exact: true }).click()
    await page.getByLabel("Token name").fill(`CLI UI test ${suffix}`)
    await page.locator("#token-team").click()
    await page.getByRole("option", { name: team.name, exact: true }).click()
    const tokenResponsePromise = page.waitForResponse((response) =>
      new URL(response.url()).pathname === "/api/cli/api-tokens" && response.request().method() === "POST")
    await page.getByRole("button", { name: "Generate Token", exact: true }).click()
    const tokenResponse = await tokenResponsePromise
    assert.ok(tokenResponse.ok())
    const issued = await tokenResponse.json()
    tokenId = issued.token_id
    assert.ok(issued.token)
    await page.getByRole("button", { name: "Done", exact: true }).click()

    await mkdir(join(directory, "translations/en"), { recursive: true })
    await mkdir(join(directory, ".curlydots"))
    await writeFile(join(directory, "translations/en", `${fileName}.js`), `module.exports = { title: ${JSON.stringify(sourceValue)} };\n`)
    await writeFile(join(directory, "screen.ts"), `const title = t(${JSON.stringify(key)});\n`)
    await writeFile(join(directory, ".curlydots/config.json"), JSON.stringify({
      schemaVersion: 1, apiEndpoint: `${cliApiBaseUrl}/api`, frontendUrl: baseUrl,
    }))
    await writeFile(join(directory, ".curlydots/auth.json"), JSON.stringify({
      schemaVersion: 1, authMethod: "api_key", tokenStorage: "file", token: issued.token,
    }), { mode: 0o600 })

    const cliExecutable = process.env.E2E_CLI_EXECUTABLE
    const cliPrefix = cliExecutable ? [] : [
      "run", "--tsconfig-override", join(cliRepository, "tsconfig.json"), join(cliRepository, "src/index.ts"),
    ]
    const result = await execute(cliExecutable ?? process.env.BUN_EXECUTABLE ?? "bun", [
      ...cliPrefix,
      "translations", "push", "--project", project.id, "--repo", directory,
      "--translations-dir", "translations", "--source", "en", "--parser", "node-module",
    ], { cwd: directory, timeout: 30_000 })
    assert.match(result.stdout, /Uploaded: 1/)

    const translationsUrl = `${baseUrl}/t/${team.slug}/p/${project.slug}/translations`
    await page.goto(translationsUrl)
    await page.getByLabel("Search keys or values").fill(key)
    await page.getByText(key, { exact: true }).click()
    const dialog = page.getByRole("dialog")
    const source = dialog.locator(".translation-row").filter({ hasText: "English" }).locator("textarea")
    await source.waitFor()
    assert.equal(await source.inputValue(), sourceValue)
    await source.fill(editedValue)
    await dialog.getByRole("button", { name: "Save", exact: true }).click()
    await dialog.getByText("Saved", { exact: true }).waitFor()

    await page.reload()
    await source.waitFor()
    assert.equal(await source.inputValue(), editedValue)
    await dialog.locator(".translation-row").filter({ hasText: "English" })
      .getByRole("button", { name: /^History \(/ }).click()
    await dialog.getByText(sourceValue, { exact: true }).waitFor()
  } finally {
    if (tokenId) {
      const csrf = await page.evaluate(() => {
        const cookie = document.cookie.split("; ").find((value) => value.startsWith("XSRF-TOKEN="))
        return cookie ? decodeURIComponent(cookie.slice("XSRF-TOKEN=".length)) : ""
      })
      const response = await page.request.delete(`${apiBaseUrl}/api/cli/api-tokens/${tokenId}`, {
        headers: { Origin: baseUrl, "X-XSRF-TOKEN": csrf },
      })
      assert.ok(response.ok())
    }
    await browser.close()
    await rm(directory, { recursive: true, force: true })
  }
})
