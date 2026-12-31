import {
  canManageProjectLifecycle,
  canSaveProjectName,
  matchesDeleteConfirmation,
  normalizeProjectName,
} from "../src/modules/projects/logic/lifecycle.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

void test("only team owners and admins can manage project lifecycle", () => {
  assert.equal(canManageProjectLifecycle("owner"), true)
  assert.equal(canManageProjectLifecycle("admin"), true)
  assert.equal(canManageProjectLifecycle("member"), false)
  assert.equal(canManageProjectLifecycle(undefined), false)
  assert.equal(canManageProjectLifecycle(""), false)
})

void test("rename save button requires permission, non-empty change, and idle state", () => {
  assert.equal(normalizeProjectName("  Marketing Site  "), "Marketing Site")
  assert.equal(canSaveProjectName({ draft: "New Name", currentName: "Old Name", canManage: true, saving: false }), true)
  assert.equal(
    canSaveProjectName({ draft: "  Old Name  ", currentName: "Old Name", canManage: true, saving: false }),
    false,
  )
  assert.equal(canSaveProjectName({ draft: "   ", currentName: "Old Name", canManage: true, saving: false }), false)
  assert.equal(
    canSaveProjectName({ draft: "New Name", currentName: "Old Name", canManage: false, saving: false }),
    false,
  )
  assert.equal(canSaveProjectName({ draft: "New Name", currentName: "Old Name", canManage: true, saving: true }), false)
})

void test("delete confirmation requires exact match and normalizes Unicode NFC/NFD", () => {
  assert.equal(matchesDeleteConfirmation("Marketing Site", "Marketing Site"), true)
  assert.equal(matchesDeleteConfirmation("Cafe\u0301", "Caf\u00e9"), true)
  assert.equal(matchesDeleteConfirmation("marketing site", "Marketing Site"), false)
  assert.equal(matchesDeleteConfirmation(" Marketing Site ", "Marketing Site"), false)
  assert.equal(matchesDeleteConfirmation("", ""), false)
})

void test("projects store rename and delete stay in sync and reject stale fetches", async (context) => {
  const storageValues = new Map()
  globalThis.window = {
    localStorage: {
      getItem: (key) => storageValues.get(key) ?? null,
      setItem: (key, value) => storageValues.set(key, value),
      removeItem: (key) => storageValues.delete(key),
    },
  }
  context.after(() => {
    delete globalThis.window
  })

  const { createServer } = await import("vite")
  const { createPinia } = await import("pinia")
  const vite = await createServer({
    configFile: false,
    server: {
      middlewareMode: true,
      hmr: false,
      watch: null,
    },
    optimizeDeps: {
      noDiscovery: true,
    },
  })
  context.after(() => vite.close())

  const { default: api } = await vite.ssrLoadModule("/src/api.ts")
  const { default: useProjectsStore } = await vite.ssrLoadModule("/src/modules/projects/stores/projects.ts")
  const store = useProjectsStore(createPinia())

  const initialProjects = [
    { id: "uuid-alpha", name: "Alpha", slug: "alpha", created_at: "2026-01-01T00:00:00Z" },
    { id: "uuid-beta", name: "Beta", slug: "beta", created_at: "2026-01-02T00:00:00Z" },
  ]

  const staleFetch = Promise.withResolvers()
  let getCallCount = 0
  context.mock.method(api, "get", () => {
    getCallCount += 1
    if (getCallCount === 1) {
      return { json: async () => ({ data: initialProjects }) }
    }
    return { json: () => staleFetch.promise }
  })

  let patchCall = null
  context.mock.method(api, "patch", (url, options) => {
    patchCall = { url, options }
    return {
      json: async () => ({
        data: { id: "uuid-alpha", name: "Zeta", slug: "alpha", created_at: "2026-01-01T00:00:00Z" },
        message: "Project renamed successfully.",
      }),
    }
  })

  let deleteCall = null
  context.mock.method(api, "delete", (url, options) => {
    deleteCall = { url, options }
    return {
      json: async () => ({ message: "Project deleted successfully." }),
    }
  })

  await store.fetchProjects("acme")
  store.syncFromRoute("alpha")
  assert.equal(store.currentProjectSlug, "alpha")
  assert.equal(store.lastProjectByTeam.acme, "alpha")

  const inflightFetch = store.fetchProjects("acme")

  const renamed = await store.renameProject("acme", "alpha", {
    name: "Zeta",
    expectedProjectId: "uuid-alpha",
  })
  assert.equal(renamed.name, "Zeta")
  assert.deepEqual(patchCall, {
    url: "api/teams/acme/projects/alpha",
    options: {
      json: {
        name: "Zeta",
        expected_project_id: "uuid-alpha",
      },
    },
  })
  assert.deepEqual(
    store.projects.map((project) => project.name),
    ["Beta", "Zeta"],
  )

  staleFetch.resolve({ data: initialProjects })
  await inflightFetch
  assert.deepEqual(
    store.projects.map((project) => project.name),
    ["Beta", "Zeta"],
  )

  await store.deleteProject("acme", "alpha", {
    expectedProjectId: "uuid-alpha",
    confirmName: "Zeta",
  })
  assert.deepEqual(deleteCall, {
    url: "api/teams/acme/projects/alpha",
    options: {
      retry: 0,
      json: {
        expected_project_id: "uuid-alpha",
        confirm_name: "Zeta",
      },
    },
  })
  assert.deepEqual(
    store.projects.map((project) => project.slug),
    ["beta"],
  )
  assert.equal(store.currentProjectSlug, undefined)
  assert.equal(store.lastProjectByTeam.acme, undefined)
})
