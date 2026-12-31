import { chromium } from "playwright"

import assert from "node:assert/strict"
import test from "node:test"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"

void test("remember me checkbox toggles when clicking its label", async () => {
  const browser = await chromium.launch({
    headless: true,
  })
  const context = await browser.newContext()
  const page = await context.newPage()

  try {
    await page.goto(`${baseUrl}/login`, {
      waitUntil: "domcontentloaded",
    })

    const rememberMeCheckbox = page.getByLabel("Remember me")
    const rememberMeLabel = page.locator("label[for='remember']")

    await rememberMeCheckbox.waitFor({
      state: "visible",
    })
    assert.equal(await rememberMeCheckbox.isChecked(), false)

    await rememberMeLabel.click()
    assert.equal(await rememberMeCheckbox.isChecked(), true)

    await rememberMeLabel.click()
    assert.equal(await rememberMeCheckbox.isChecked(), false)
  } finally {
    await context.close()
    await browser.close()
  }
})
