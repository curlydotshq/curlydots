import { chromium } from "playwright"

import assert from "node:assert/strict"
import test from "node:test"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"

void test("saved project secret previews appear without reloading", async () => {
  const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH
  const browser = await chromium.launch({
    headless: true,
    ...(executablePath
      ? {
          executablePath,
        }
      : {}),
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

    const settingsApiPattern = "**/api/teams/async-avengers/projects/edge-functioneers/settings"
    let loadedSettingsResponse
    let submittedSettings
    let corsHeaders = {}

    await page.route(settingsApiPattern, async (route) => {
      const request = route.request()

      if (request.method() === "GET") {
        const response = await route.fetch()
        loadedSettingsResponse = await response.json()
        corsHeaders = Object.fromEntries(
          Object.entries(response.headers()).filter(([name]) => name.startsWith("access-control-")),
        )
        await route.fulfill({
          response,
        })
        return
      }

      if (request.method() === "PUT") {
        assert.ok(loadedSettingsResponse, "expected project settings to load before saving")
        submittedSettings = request.postDataJSON()

        const responseSettings = {
          ...loadedSettingsResponse.data,
          ...submittedSettings,
          github_access_token_preview: "g**********e",
          github_webhook_secret_preview: "c**********e",
        }
        delete responseSettings.github_access_token
        delete responseSettings.github_webhook_secret

        await route.fulfill({
          status: 200,
          headers: {
            ...corsHeaders,
            "content-type": "application/json",
          },
          body: JSON.stringify({
            ...loadedSettingsResponse,
            data: responseSettings,
            message: "Project settings updated successfully.",
          }),
        })
        return
      }

      await route.continue()
    })

    await page.goto(`${baseUrl}/t/async-avengers/p/edge-functioneers/settings`, {
      waitUntil: "domcontentloaded",
    })

    await page
      .getByRole("combobox", {
        name: "Mode",
      })
      .click()
    await page
      .getByRole("option", {
        name: "GitHub Pull Request",
      })
      .click()
    await page
      .getByRole("combobox", {
        name: "PR creation",
      })
      .click()
    await page
      .getByRole("option", {
        name: "Automatic",
      })
      .click()

    await page.getByLabel("GitHub Repository").fill("octo/example")
    await page.getByLabel("GitHub Base Branch").fill("main")
    await page.getByLabel("GitHub Access Token").fill("github_pat_codex_preview_probe")
    await page.locator("#github-webhook-secret").fill("codex-webhook-probe")
    await page
      .getByRole("button", {
        name: "Save",
      })
      .click()

    await page.getByText("Project settings updated successfully.").waitFor({
      state: "visible",
    })

    assert.equal(submittedSettings.github_access_token, "github_pat_codex_preview_probe")
    assert.equal(submittedSettings.github_webhook_secret, "codex-webhook-probe")

    const githubAccessTokenInput = page.locator("#github-access-token")
    assert.equal(await githubAccessTokenInput.inputValue(), "g**********e")
    assert.equal(await githubAccessTokenInput.getAttribute("type"), "text")
    assert.match((await githubAccessTokenInput.getAttribute("class")) ?? "", /github-token-preview-input/)

    const githubWebhookSecretInput = page.locator("#github-webhook-secret")
    assert.equal(await githubWebhookSecretInput.inputValue(), "c**********e")
    assert.equal(await githubWebhookSecretInput.getAttribute("type"), "text")
    assert.match((await githubWebhookSecretInput.getAttribute("class")) ?? "", /github-token-preview-input/)
  } finally {
    await context.close()
    await browser.close()
  }
})
