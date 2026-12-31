import assert from "node:assert/strict"
import { test } from "node:test"

const team = (slug, name) => ({ id: `uuid-${slug}`, name, slug, role: "owner", created_at: "2026-01-01T00:00:00Z" })

void test("renaming and forgetting a team stay in sync and survive a stale team list", async (context) => {
  const storage = new Map([
    ["lastProjectByTeam", '{"alpha":"site","beta":"app"}'],
  ])
  globalThis.window = {
    localStorage: {
      getItem: (key) => storage.get(key) ?? null,
      setItem: (key, value) => storage.set(key, value),
      removeItem: (key) => storage.delete(key),
    },
  }
  context.after(() => {
    delete globalThis.window
  })

  const { createServer } = await import("vite")
  const { createPinia } = await import("pinia")
  const vite = await createServer({
    configFile: false,
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
  })
  context.after(() => vite.close())

  const { default: api } = await vite.ssrLoadModule("/src/api.ts")
  const { deleteTeam } = await vite.ssrLoadModule("/src/modules/teams/api/teams.ts")
  const { default: useTeamsStore } = await vite.ssrLoadModule("/src/modules/teams/stores/teams.ts")
  const { default: useProjectsStore } = await vite.ssrLoadModule("/src/modules/projects/stores/projects.ts")
  const pinia = createPinia()
  const teams = useTeamsStore(pinia)
  const projects = useProjectsStore(pinia)

  const initial = [team("alpha", "Alpha"), team("beta", "Beta")]
  const responses = [Promise.resolve({ data: initial })]
  context.mock.method(api, "get", () => ({ json: () => responses.shift() }))
  const patch = context.mock.method(api, "patch", () => ({
    json: async () => ({ data: team("alpha", "Zeta"), message: "" }),
  }))
  const remove = context.mock.method(api, "delete", () => ({ json: async () => ({ message: "" }) }))

  await teams.fetchTeams()
  teams.syncFromRoute("alpha")

  const beforeRename = Promise.withResolvers()
  responses.push(beforeRename.promise)
  const staleRename = teams.fetchTeams()
  await teams.renameTeam("alpha", "Zeta")
  beforeRename.resolve({ data: initial })
  await staleRename
  assert.deepEqual(patch.mock.calls[0].arguments, ["api/teams/alpha", { json: { name: "Zeta" } }])
  assert.deepEqual(
    teams.teams.map(({ name }) => name),
    ["Beta", "Zeta"],
  )
  assert.equal(teams.currentTeam.name, "Zeta")
  assert.equal(teams.isLoading, false)

  await deleteTeam("alpha", { expectedTeamId: "uuid-alpha", confirmName: "Zeta" })
  const [url, options] = remove.mock.calls[0].arguments
  assert.equal(url, "api/teams/alpha")
  assert.equal(options.retry, 0)
  assert.deepEqual(options.json, { expected_team_id: "uuid-alpha", confirm_name: "Zeta" })

  const beforeForget = Promise.withResolvers()
  responses.push(beforeForget.promise)
  const staleForget = teams.fetchTeams()
  projects.teamSlug = "alpha"
  projects.projects = [{ id: "p", name: "Site", slug: "site" }]
  teams.forgetTeam("alpha")
  projects.forgetTeam("alpha")
  beforeForget.resolve({ data: initial })
  await staleForget
  assert.deepEqual(
    teams.teams.map(({ slug }) => slug),
    ["beta"],
  )
  assert.equal(teams.currentTeamSlug, "beta")
  assert.equal(storage.get("lastTeamSlug"), "beta")
  assert.equal(projects.teamSlug, undefined)
  assert.deepEqual(projects.projects, [])
  assert.equal(storage.get("lastProjectByTeam"), '{"beta":"app"}')

  teams.forgetTeam("beta")
  assert.equal(teams.currentTeamSlug, undefined)
  assert.equal(storage.has("lastTeamSlug"), false)
})
