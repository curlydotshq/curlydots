import { chromium } from "playwright"

import assert from "node:assert/strict"
import test from "node:test"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"

void test("user menu popover opens on demand and actions navigate correctly", async () => {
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

    const userMenuTrigger = page.getByRole("button", {
      name: "User menu",
    })
    const settingsMenuItem = page.getByRole("button", {
      name: "Settings",
    })
    const logoutMenuItem = page.getByRole("button", {
      name: "Log out",
    })

    assert.equal(await settingsMenuItem.isVisible(), false)
    assert.equal(await logoutMenuItem.isVisible(), false)

    await userMenuTrigger.click()
    await settingsMenuItem.waitFor({
      state: "visible",
    })
    await logoutMenuItem.waitFor({
      state: "visible",
    })

    await settingsMenuItem.click()
    await page.waitForURL(/\/settings\/profile$/)

    const saveChangesButton = page.getByRole("button", {
      name: "Save Changes",
    })
    const confirmPasswordInput = page.locator("#confirm-password input[type='password']")

    assert.equal(await confirmPasswordInput.isDisabled(), true)

    await page.getByLabel("Email Address").fill("local+changed@curlydots.com")
    assert.equal(await confirmPasswordInput.isDisabled(), false)
    await saveChangesButton.click()
    await page.getByText("Please confirm your current password to save these changes.").waitFor({
      state: "visible",
    })

    await page.getByLabel("Email Address").fill("local@curlydots.com")
    await page.locator("#new-password input[type='password']").fill("new-password-123")
    await page.locator("#new-password-confirmation input[type='password']").fill("new-password-123")
    assert.equal(await confirmPasswordInput.isDisabled(), false)
    await saveChangesButton.click()
    await page.getByText("Please confirm your current password to save these changes.").waitFor({
      state: "visible",
    })

    await userMenuTrigger.click()
    await logoutMenuItem.waitFor({
      state: "visible",
    })
    await logoutMenuItem.click()
    await page.waitForURL(/\/login$/)
  } finally {
    await context.close()
    await browser.close()
  }
})
