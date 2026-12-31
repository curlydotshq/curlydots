import assert from "node:assert/strict"
import { test } from "node:test"
import manifest from "../package.json" with { type: "json" }
import lockfile from "../package-lock.json" with { type: "json" }

await test("PrimeVue dependencies stay pinned to MIT releases", () => {
  for (const [name, version] of Object.entries({
    primevue: "4.5.5",
    "@primeuix/themes": "2.0.3",
    primeicons: "7.0.0",
  })) {
    assert.equal(manifest.dependencies[name], version, name)
    const entry = lockfile.packages[`node_modules/${name}`]
    assert.equal(entry.version, version, name)
    assert.equal(entry.license, "MIT", name)
  }
})
