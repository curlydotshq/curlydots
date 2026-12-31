import scrub from "../src/errorEventScrubber.ts"
import assert from "node:assert/strict"
import { describe, test } from "node:test"

void describe("error event scrubber", () => {
  void test("removes tokens in links from every part of an event", () => {
    const event = {
      request: {
        url: "https://app.curlydots.com/reset-password?token=secret&email=a@b.test",
        headers: { Referer: "https://app.curlydots.com/invitations/1?token=secret" },
      },
      breadcrumbs: [
        {
          category: "navigation",
          data: { from: "/login?redirect=%2Femail%2Fverify%3Fsignature%3Dsecret", to: "/dashboard" },
        },
      ],
      exception: { values: [{ value: "Request failed: GET https://api.curlydots.com/api/x?token=secret" }] },
    }

    const result = scrub(event)

    assert.doesNotMatch(JSON.stringify(result), /secret|a@b\.test/u)
    assert.equal(result.request.url, "https://app.curlydots.com/reset-password")
    assert.equal(result.breadcrumbs[0].data.to, "/dashboard")
  })

  void test("removes provider keys and keeps ordinary text", () => {
    assert.equal(scrub("bad key sk-proj-Ab3dEf6hIj9kLmNoPq"), "bad key [redacted]")
    assert.equal(scrub("bad key AIzaSyD4nG3r0usK3yM4t3r14lH3"), "bad key [redacted]")
    assert.equal(scrub("Is this an error? Yes"), "Is this an error? Yes")
    assert.deepEqual(scrub({ line: 3, missing: null }), { line: 3, missing: null })
  })
})
