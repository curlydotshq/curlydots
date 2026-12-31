import { chromium } from "playwright"

import assert from "node:assert/strict"
import test from "node:test"

const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:5173"

void test("token creation reports server errors and field validation errors", async () => {
  const browser = await chromium.launch({
    headless: true,
    channel: process.env.PLAYWRIGHT_CHROMIUM_CHANNEL,
  })
  const page = await browser.newPage()
  let tokenStatus = 500
  const unexpectedRequests = []

  try {
    await page.route(
      (url) => url.pathname.startsWith("/api/"),
      async (route) => {
        const path = new URL(route.request().url()).pathname
        let status = 200
        let body = {}

        if (path === "/api/user") {
          body = {
            id: "user-1",
            name: "Local User",
            email: "local@curlydots.com",
          }
        } else if (path === "/api/teams") {
          body = {
            data: [
              {
                id: "team-1",
                name: "Local Team",
                slug: "local-team",
              },
            ],
          }
        } else if (path === "/api/teams/local-team/projects") {
          body = {
            data: [],
          }
        } else if (path === "/api/cli/api-tokens" && route.request().method() === "POST") {
          status = tokenStatus
          body =
            tokenStatus === 422
              ? {
                  message: "Invalid token name.",
                  errors: {
                    name: [
                      "Choose a different token name.",
                    ],
                  },
                }
              : {
                  message: "Token service unavailable.",
                }
        } else if (path === "/api/cli/api-tokens") {
          body = {
            data: [],
            meta: {
              current_page: 1,
              per_page: 15,
              total: 0,
              last_page: 1,
            },
          }
        } else if (path === "/api/invitations/pending") {
          body = {
            data: null,
          }
        } else {
          unexpectedRequests.push(path)
          status = 404
        }

        await route.fulfill({
          status,
          contentType: "application/json",
          body: JSON.stringify(body),
        })
      },
    )

    await page.goto(`${baseUrl}/settings/api-tokens`)
    await page
      .getByRole("button", {
        name: "Create Token",
        exact: true,
      })
      .click()
    await page.getByLabel("Token name").fill("Local CLI")
    await page
      .getByRole("button", {
        name: "Generate Token",
        exact: true,
      })
      .click()
    await page
      .getByText("Token service unavailable.", {
        exact: true,
      })
      .waitFor()

    tokenStatus = 422
    await page
      .getByRole("button", {
        name: "Generate Token",
        exact: true,
      })
      .click()
    await page
      .getByText("Choose a different token name.", {
        exact: true,
      })
      .waitFor()
    assert.equal(
      await page
        .getByText("Token service unavailable.", {
          exact: true,
        })
        .count(),
      0,
    )
    assert.equal(
      await page
        .getByText("Invalid token name.", {
          exact: true,
        })
        .count(),
      0,
    )
    assert.deepEqual(unexpectedRequests, [])
  } finally {
    await browser.close()
  }
})
