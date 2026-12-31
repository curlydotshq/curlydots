import { projectTarget, teamTarget, matchingProjects } from "../src/modules/projects/logic/navigation.ts"
import { readSelection, readProjects, selectedSlug, writeSelection } from "../src/modules/teams/logic/selection.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

const projects = [
  {
    name: "First",
    slug: "first",
  },
  {
    name: "Marketing",
    slug: "landing-page",
  },
]

void test("project selection retains only project scope and discards filters and fragments", () => {
  for (const route of [
    "dashboard",
    "team-projects",
    "team-members",
    "team-settings",
    "team-benchmarks",
    "teams",
    "settings-profile",
    "project-translations",
    "project-settings",
  ]) {
    assert.deepEqual(projectTarget(route, "team", "next"), {
      name: route === "project-settings" ? route : "project-translations",
      params: {
        teamSlug: "team",
        projectSlug: "next",
      },
    })
  }
})

void test("team switching keeps team pages, otherwise uses only a remembered project", () => {
  for (const name of [
    "team-projects",
    "team-members",
    "team-settings",
    "team-benchmarks",
    "team-usage",
    "team-billing",
    "team-settings",
  ]) {
    assert.deepEqual(teamTarget(name, "new", "saved"), {
      name,
      params: {
        teamSlug: "new",
      },
    })
  }
  assert.deepEqual(teamTarget("dashboard", "new", "saved"), projectTarget(null, "new", "saved"))
  assert.deepEqual(teamTarget("project-settings", "new"), {
    name: "team-projects",
    params: {
      teamSlug: "new",
    },
  })
})

void test("route, current selection, remembered selection and first available slug have descending priority", () => {
  assert.equal(selectedSlug(projects, "first", "landing-page"), "first")
  assert.equal(selectedSlug(projects, null, "landing-page", "first"), "landing-page")
  assert.equal(selectedSlug(projects, null, undefined, "landing-page"), "landing-page")
  assert.equal(selectedSlug(projects, "gone"), "first")
  assert.equal(selectedSlug([], "gone"), undefined)
})

void test("project search matches name and slug ignoring case and whitespace", () => {
  for (const query of ["MARKET", "  PAGE "]) {
    assert.deepEqual(matchingProjects(projects, query), [projects[1]])
  }
  assert.deepEqual(matchingProjects(projects, "missing"), [])
})

void test("selection storage works without a browser and tolerates corrupt or unavailable storage", (context) => {
  assert.deepEqual(readProjects(), {})
  const values = new Map()
  globalThis.window = {
    localStorage: {
      getItem: (key) => values.get(key),
      setItem: (key, value) => values.set(key, value),
      removeItem: (key) => values.delete(key),
    },
  }
  context.after(() => {
    delete globalThis.window
  })
  writeSelection("lastTeamSlug", "second")
  assert.equal(readSelection("lastTeamSlug"), "second")
  writeSelection("lastTeamSlug")
  assert.equal(readSelection("lastTeamSlug"), undefined)
  writeSelection("lastProjectByTeam", '{"aa":"one","bb":"two","bad":false}')
  assert.deepEqual(readProjects(), {
    aa: "one",
    bb: "two",
  })
  writeSelection("lastProjectByTeam", "{invalid")
  assert.deepEqual(readProjects(), {})
  globalThis.window = {
    get localStorage() {
      throw new Error("disabled")
    },
  }
  writeSelection("lastTeamSlug", "second")
  assert.equal(readSelection("lastTeamSlug"), undefined)
})

void test("late project responses cannot replace a newer team or repopulate state after logout", async (context) => {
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
  const first = Promise.withResolvers()
  const second = Promise.withResolvers()
  const pending = [first, second]
  context.mock.method(api, "get", () => ({
    json: () => pending.shift().promise,
  }))
  const oldRequest = store.fetchProjects("old")
  const currentRequest = store.fetchProjects("current")
  second.resolve({
    data: projects,
  })
  await currentRequest
  store.syncFromRoute("landing-page")
  store.syncFromRoute(null)
  first.resolve({
    data: [],
  })
  await oldRequest
  assert.equal(store.currentProjectSlug, "landing-page")
  assert.equal(store.teamSlug, "current")
  assert.equal(store.isLoading, false)
  const third = Promise.withResolvers()
  pending.push(third)
  const anotherRequest = store.fetchProjects("another")
  assert.equal(store.currentProject, undefined)
  assert.deepEqual(store.projects, [])
  store.clearProjects()
  third.resolve({
    data: projects,
  })
  await anotherRequest
  assert.deepEqual(store.projects, [])
  assert.deepEqual(store.lastProjectByTeam, {})
})
