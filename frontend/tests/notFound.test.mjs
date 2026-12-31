import { createMemoryHistory, createRouter } from "vue-router"

import {
  hasInAppBackHistory,
  hasTeamLoadError,
  isLoadingTeamRoute,
  isRememberedProjectNavigation,
  isUnknownProjectRoute,
  isUnknownTeamRoute,
  notFoundActions,
  notFoundCopy,
  projectLookupKey,
  routeProjectSlugForActiveTeam,
  shouldFetchTeamsForNavigation,
  shouldRevalidateMissingProject,
  shouldSyncTeamsForRoute,
} from "../src/notFound.ts"
import assert from "node:assert/strict"
import { describe, test } from "node:test"

void describe("not found copy and recovery actions", () => {
  void test("provides distinct 404 copy for page, team, and project states", () => {
    assert.equal(notFoundCopy("page").code, "404")
    assert.equal(notFoundCopy("page").title, "Page not found")
    assert.equal(notFoundCopy("team").title, "Team not found")
    assert.match(notFoundCopy("team").description, /don't have access/u)
    assert.equal(notFoundCopy("project").title, "Project not found")
  })

  void test("returns dashboard and optional back actions for authenticated unmatched pages", () => {
    const withoutBack = notFoundActions({
      kind: "page",
      authenticated: true,
      canGoBack: false,
    })
    assert.deepEqual(
      withoutBack.map((action) => [action.id, action.to]),
      [["dashboard", "/dashboard"]],
    )

    const withBack = notFoundActions({
      kind: "page",
      authenticated: true,
      canGoBack: true,
    })
    assert.deepEqual(
      withBack.map((action) => action.id),
      ["dashboard", "back"],
    )
  })

  void test("includes contextual team and project recovery actions", () => {
    const teamActions = notFoundActions({
      kind: "team",
      authenticated: true,
      canGoBack: true,
    })
    assert.deepEqual(
      teamActions.map((action) => [action.id, action.to]),
      [
        ["dashboard", "/dashboard"],
        ["teams", "/teams"],
        ["back", undefined],
      ],
    )

    const projectActions = notFoundActions({
      kind: "project",
      authenticated: true,
      teamSlug: "acme",
      canGoBack: false,
    })
    assert.deepEqual(
      projectActions.map((action) => [action.id, action.to]),
      [
        ["dashboard", "/dashboard"],
        ["team-projects", { name: "team-projects", params: { teamSlug: "acme" } }],
      ],
    )
  })

  void test("sends guests to /login without a broken redirect query", () => {
    const guestActions = notFoundActions({
      kind: "page",
      authenticated: false,
      canGoBack: true,
    })
    assert.deepEqual(
      guestActions.map((action) => [action.id, action.to]),
      [
        ["login", "/login"],
        ["back", undefined],
      ],
    )
  })

  void test("detects in-app back history and remembered-project navigation state", () => {
    assert.equal(hasInAppBackHistory({ back: "/dashboard" }), true)
    assert.equal(hasInAppBackHistory({ back: null }), false)
    assert.equal(hasInAppBackHistory({ back: "" }), false)
    assert.equal(hasInAppBackHistory(null), false)
    assert.equal(hasInAppBackHistory(undefined), false)

    assert.equal(isRememberedProjectNavigation({ rememberedProject: true }), true)
    assert.equal(isRememberedProjectNavigation({ rememberedProject: false }), false)
    assert.equal(isRememberedProjectNavigation({}), false)
    assert.equal(isRememberedProjectNavigation(null), false)
  })
})

void describe("unknown team and project route detection", () => {
  void test("flags unknown teams only after teams have finished loading without errors", () => {
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "missing",
        loaded: false,
        teams: [],
      }),
      false,
    )
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "missing",
        loaded: true,
        error: "Failed to load teams",
        teams: [{ slug: "acme" }],
      }),
      false,
    )
    assert.equal(
      hasTeamLoadError({
        routeTeamSlug: "missing",
        loaded: true,
        error: "Failed to load teams",
        teams: [{ slug: "acme" }],
      }),
      true,
    )
    assert.equal(
      isLoadingTeamRoute({
        routeTeamSlug: "missing",
        loaded: true,
        isLoading: true,
        teams: [{ slug: "acme" }],
      }),
      true,
    )
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "missing",
        loaded: true,
        isLoading: true,
        teams: [{ slug: "acme" }],
      }),
      false,
    )
    assert.equal(
      isLoadingTeamRoute({
        routeTeamSlug: "acme",
        loaded: true,
        isLoading: true,
        teams: [{ slug: "acme" }],
      }),
      false,
    )
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "acme",
        loaded: true,
        teams: [{ slug: "acme" }],
      }),
      false,
    )
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "missing",
        loaded: true,
        teams: [{ slug: "acme" }],
      }),
      true,
    )
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "missing",
        loaded: true,
        teams: [],
      }),
      true,
    )
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: undefined,
        loaded: true,
        teams: [],
      }),
      false,
    )
  })

  void test("never syncs a project slug from an unknown team onto the active fallback team", () => {
    assert.equal(routeProjectSlugForActiveTeam("missing", "acme", "web"), null)
    assert.equal(routeProjectSlugForActiveTeam(undefined, "acme", "web"), null)
    assert.equal(routeProjectSlugForActiveTeam("acme", "acme", "web"), "web")
    assert.equal(routeProjectSlugForActiveTeam("acme", "acme", undefined), null)
  })

  void test("revalidates a missing project once before declaring project not found", () => {
    const base = {
      isUnknownTeam: false,
      routeTeamSlug: "acme",
      routeProjectSlug: "missing",
      currentTeamSlug: "acme",
      projectsTeamSlug: "acme",
      isLoading: false,
      error: undefined,
      projects: [{ slug: "web" }],
      revalidatedProjectKey: null,
    }

    assert.equal(shouldRevalidateMissingProject(base), true)
    assert.equal(isUnknownProjectRoute(base), false)

    const afterRevalidation = {
      ...base,
      revalidatedProjectKey: projectLookupKey("acme", "missing"),
    }
    assert.equal(shouldRevalidateMissingProject(afterRevalidation), false)
    assert.equal(isUnknownProjectRoute(afterRevalidation), true)

    assert.equal(isUnknownProjectRoute({ ...afterRevalidation, routeProjectSlug: "web" }), false)
    assert.equal(isUnknownProjectRoute({ ...afterRevalidation, isUnknownTeam: true }), false)
    assert.equal(isUnknownProjectRoute({ ...afterRevalidation, isLoading: true }), false)
    assert.equal(isUnknownProjectRoute({ ...afterRevalidation, error: "Failed to load projects" }), false)
    assert.equal(isUnknownProjectRoute({ ...afterRevalidation, projectsTeamSlug: "other-team" }), false)
    assert.equal(isUnknownProjectRoute({ ...afterRevalidation, currentTeamSlug: "other-team" }), false)
    assert.equal(isUnknownProjectRoute({ ...afterRevalidation, routeProjectSlug: undefined }), false)
  })

  void test("hydrates and revalidates teams when needed without fetching for guests", () => {
    assert.equal(shouldSyncTeamsForRoute(true, "dashboard", true), true)
    assert.equal(shouldSyncTeamsForRoute(undefined, "not-found", true), true)
    assert.equal(shouldSyncTeamsForRoute(undefined, "not-found", false), false)
    assert.equal(shouldSyncTeamsForRoute(undefined, "login", false), false)

    assert.equal(
      shouldFetchTeamsForNavigation({
        routeMetaAuth: undefined,
        routeName: "not-found",
        fromName: undefined,
        isAuthenticated: false,
        teamsLoaded: false,
        teams: [],
      }),
      false,
    )
    assert.equal(
      shouldFetchTeamsForNavigation({
        routeMetaAuth: undefined,
        routeName: "not-found",
        fromName: undefined,
        isAuthenticated: true,
        teamsLoaded: false,
        teams: [],
      }),
      true,
    )
    assert.equal(
      shouldFetchTeamsForNavigation({
        routeMetaAuth: true,
        routeName: "team-projects",
        fromName: "dashboard",
        isAuthenticated: true,
        routeTeamSlug: "acme",
        teamsLoaded: true,
        teams: [{ slug: "acme" }],
      }),
      false,
    )
    assert.equal(
      shouldFetchTeamsForNavigation({
        routeMetaAuth: true,
        routeName: "team-projects",
        fromName: "dashboard",
        isAuthenticated: true,
        routeTeamSlug: "newly-added",
        teamsLoaded: true,
        teams: [{ slug: "acme" }],
      }),
      true,
    )
  })
})

void describe("router catch-all, guards, and bare scope redirects", () => {
  void test("matches unknown paths to not-found and redirects bare team/project scopes", async (context) => {
    const { createServer } = await import("vite")
    const vite = await createServer({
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

    const { routes } = await vite.ssrLoadModule("/src/router.ts")
    const testRouter = createRouter({
      history: createMemoryHistory(),
      routes,
    })

    for (const path of ["/does-not-exist", "/settings/unknown", "/t/acme/unknown", "/t/acme/p/web/unknown"]) {
      const resolved = testRouter.resolve(path)
      assert.equal(resolved.name, "not-found", `Expected ${path} to resolve to not-found`)
      assert.equal(resolved.meta.auth, undefined)
      assert.equal(resolved.meta.guest, undefined)
    }

    await testRouter.push("/t/acme")
    assert.equal(testRouter.currentRoute.value.name, "team-projects")
    assert.equal(testRouter.currentRoute.value.fullPath, "/t/acme/projects")

    await testRouter.push("/t/acme/p/web")
    assert.equal(testRouter.currentRoute.value.name, "project-translations")
    assert.equal(testRouter.currentRoute.value.fullPath, "/t/acme/p/web/translations")
  })

  void test("production guards keep guests on 404, hydrate teams for auth 404, and revalidate unknown team slugs without redirecting", async (context) => {
    const { createServer } = await import("vite")
    const { createPinia, setActivePinia } = await import("pinia")
    const vite = await createServer({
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

    setActivePinia(createPinia())
    const { default: api } = await vite.ssrLoadModule("/src/api.ts")
    const { default: useAuthStore } = await vite.ssrLoadModule("/src/modules/auth/stores/auth.ts")
    const { default: useTeamsStore } = await vite.ssrLoadModule("/src/modules/teams/stores/teams.ts")
    const { default: router } = await vite.ssrLoadModule("/src/router.ts")

    let userResponse = null
    let teamsFetchCount = 0
    let teamsPayload = [{ id: "1", name: "Acme", slug: "acme", created_at: "2026-01-01T00:00:00Z" }]
    let failTeamsFetch = false
    let pendingTeamsGate = null

    context.mock.method(api, "get", (url) => ({
      json: async () => {
        if (url === "api/user") {
          if (!userResponse) {
            throw new Error("Unauthenticated")
          }
          return userResponse
        }
        if (url === "api/teams") {
          teamsFetchCount += 1
          if (pendingTeamsGate) {
            await pendingTeamsGate.promise
          }
          if (failTeamsFetch) {
            throw new Error("Network error")
          }
          return { data: teamsPayload }
        }
        return { data: null }
      },
    }))

    // Guest hits unknown path -> stays on 404 without redirecting to /login or fetching teams
    await router.push("/missing-guest-page")
    assert.equal(router.currentRoute.value.name, "not-found")
    assert.equal(router.currentRoute.value.fullPath, "/missing-guest-page")
    assert.equal(teamsFetchCount, 0)

    // Authenticate user -> cold 404 hydrates teams for AppLayout sidebar
    const authStore = useAuthStore()
    const teamsStore = useTeamsStore()
    userResponse = { id: 1, name: "Paul", email: "paul@example.com", is_superadmin: false }
    authStore.user = userResponse

    await router.push("/missing-auth-page")
    assert.equal(router.currentRoute.value.name, "not-found")
    assert.equal(router.currentRoute.value.fullPath, "/missing-auth-page")
    assert.equal(teamsFetchCount, 1)
    assert.equal(teamsStore.currentTeamSlug, "acme")

    // Unknown team slug revalidates teams, keeps URL intact (no redirect to /teams), and keeps sidebar on fallback team
    await router.push("/t/missing-team/p/web/translations")
    assert.equal(router.currentRoute.value.name, "project-translations")
    assert.equal(router.currentRoute.value.fullPath, "/t/missing-team/p/web/translations")
    assert.equal(teamsFetchCount, 2)
    assert.equal(teamsStore.currentTeamSlug, "acme")
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "missing-team",
        loaded: teamsStore.loaded,
        teams: teamsStore.teams,
      }),
      true,
    )

    // Newly added team mid-session is discovered via revalidation instead of producing a false 404
    teamsPayload = [...teamsPayload, { id: "2", name: "Beta", slug: "beta", created_at: "2026-01-02T00:00:00Z" }]
    await router.push("/t/beta/projects")
    assert.equal(router.currentRoute.value.fullPath, "/t/beta/projects")
    assert.equal(teamsFetchCount, 3)
    assert.equal(teamsStore.currentTeamSlug, "beta")

    // Failed mid-session team revalidation (loaded stays true, error is set) shows retry instead of a false 404
    failTeamsFetch = true
    await router.push("/t/gamma/projects")
    assert.equal(teamsStore.loaded, true)
    assert.equal(teamsStore.error, "Failed to load teams")
    assert.equal(
      hasTeamLoadError({
        routeTeamSlug: "gamma",
        loaded: teamsStore.loaded,
        error: teamsStore.error,
        teams: teamsStore.teams,
      }),
      true,
    )
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "gamma",
        loaded: teamsStore.loaded,
        error: teamsStore.error,
        teams: teamsStore.teams,
      }),
      false,
    )

    // While retry is in flight (loaded stays true, error cleared, isLoading true), show loading instead of a false 404
    teamsPayload = [...teamsPayload, { id: "3", name: "Gamma", slug: "gamma", created_at: "2026-01-03T00:00:00Z" }]
    failTeamsFetch = false
    pendingTeamsGate = Promise.withResolvers()
    const retryPromise = teamsStore.fetchTeams()
    const pendingState = {
      routeTeamSlug: "gamma",
      loaded: teamsStore.loaded,
      isLoading: teamsStore.isLoading,
      error: teamsStore.error,
      teams: teamsStore.teams,
    }
    assert.equal(isLoadingTeamRoute(pendingState), true)
    assert.equal(hasTeamLoadError(pendingState), false)
    assert.equal(isUnknownTeamRoute(pendingState), false)

    // Retry resolves and discovers the newly-added team
    pendingTeamsGate.resolve()
    pendingTeamsGate = null
    await retryPromise
    teamsStore.syncFromRoute("gamma")
    assert.equal(teamsStore.error, undefined)
    assert.equal(teamsStore.currentTeamSlug, "gamma")

    // Failed initial teams fetch does not falsely classify team as unknown, and retry recovers route selection
    teamsStore.clearTeams()
    failTeamsFetch = true
    await router.push("/t/beta/members")
    assert.equal(teamsStore.loaded, false)
    assert.equal(teamsStore.error, "Failed to load teams")
    assert.equal(
      hasTeamLoadError({
        routeTeamSlug: "beta",
        loaded: teamsStore.loaded,
        error: teamsStore.error,
        teams: teamsStore.teams,
      }),
      true,
    )
    assert.equal(
      isUnknownTeamRoute({
        routeTeamSlug: "beta",
        loaded: teamsStore.loaded,
        error: teamsStore.error,
        teams: teamsStore.teams,
      }),
      false,
    )

    failTeamsFetch = false
    await teamsStore.fetchTeams()
    teamsStore.syncFromRoute("beta")
    assert.equal(teamsStore.loaded, true)
    assert.equal(teamsStore.currentTeamSlug, "beta")
  })
})
