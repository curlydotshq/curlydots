import { QueryClient, VueQueryPlugin } from "@tanstack/vue-query"
import { createPinia, setActivePinia } from "pinia"
import { createServer } from "vite"
import { createSSRApp, h } from "vue"
import { createMemoryHistory, createRouter } from "vue-router"
import { renderToString } from "vue/server-renderer"

import { resolveGlobalAlert, shouldFetchTeamBillingStatus } from "../src/modules/billing/logic/globalAlert.ts"
import assert from "node:assert/strict"
import { test } from "node:test"

const healthyBilling = {
  ai_paused: false,
  ai_paused_reason: null,
  can_manage: true,
  credit_balance_usd_micros: 10_000_000,
  credit_low: false,
  credit_transactions: [{ type: "starter_grant" }],
  payment_failed: false,
  payment_failed_downgrade_at: null,
  subscription_status: "active",
}

await test("global billing status only fetches on matched team-scoped routes when billing is enabled", () => {
  assert.equal(
    shouldFetchTeamBillingStatus({
      billingEnabled: true,
      routeName: "project-translations",
      teamSlug: "acme",
      currentTeamSlug: "acme",
    }),
    true,
  )
  assert.equal(
    shouldFetchTeamBillingStatus({
      billingEnabled: false,
      routeName: "project-translations",
      teamSlug: "acme",
      currentTeamSlug: "acme",
    }),
    false,
  )
  assert.equal(
    shouldFetchTeamBillingStatus({
      billingEnabled: true,
      routeName: "team-billing",
      teamSlug: "acme",
      currentTeamSlug: "acme",
    }),
    false,
  )
  assert.equal(
    shouldFetchTeamBillingStatus({
      billingEnabled: true,
      routeName: "dashboard",
      teamSlug: undefined,
      currentTeamSlug: "acme",
    }),
    false,
  )
  assert.equal(
    shouldFetchTeamBillingStatus({
      billingEnabled: true,
      routeName: "project-translations",
      teamSlug: "other",
      currentTeamSlug: "acme",
    }),
    false,
  )
})

await test("global alert picks highest-priority state with error severity for hard stops and warn for others", () => {
  assert.equal(
    resolveGlobalAlert({ billing: healthyBilling, teamSlug: "acme", routeName: "project-translations" }),
    null,
  )

  const downgradeAt = "2027-02-15T12:00:00Z"
  const downgradeLabel = new Date(downgradeAt).toLocaleDateString()

  const canceled = resolveGlobalAlert({
    billing: {
      ...healthyBilling,
      payment_failed: true,
      subscription_status: "canceled",
      payment_failed_downgrade_at: downgradeAt,
      ai_paused: true,
      ai_paused_reason: "key_rejected",
    },
    teamSlug: "acme",
    routeName: "project-translations",
  })
  assert.equal(canceled.key, "payment_failed_canceled")
  assert.equal(canceled.severity, "error")
  assert.ok(canceled.message.includes(downgradeLabel))
  assert.deepEqual(canceled.actions, [
    { label: "Restart Cloud", to: { name: "team-billing", params: { teamSlug: "acme" } } },
  ])

  const failed = resolveGlobalAlert({
    billing: {
      ...healthyBilling,
      payment_failed: true,
      subscription_status: "past_due",
      payment_failed_downgrade_at: downgradeAt,
      ai_paused: true,
      ai_paused_reason: "payment_failed",
    },
    teamSlug: "acme",
    routeName: "project-questions",
  })
  assert.equal(failed.key, "payment_failed")
  assert.equal(failed.severity, "error")
  assert.ok(failed.message.includes(downgradeLabel))
  assert.deepEqual(failed.actions, [
    { label: "Update payment method", to: { name: "team-billing", params: { teamSlug: "acme" } } },
  ])

  const rejected = resolveGlobalAlert({
    billing: { ...healthyBilling, ai_paused: true, ai_paused_reason: "key_rejected" },
    teamSlug: "acme",
    routeName: "project-glossary",
  })
  assert.equal(rejected.key, "key_rejected")
  assert.equal(rejected.severity, "error")
  assert.deepEqual(rejected.actions, [
    { label: "Replace or remove key", to: { name: "team-settings", params: { teamSlug: "acme" }, query: { section: "ai-key" } } },
  ])

  const planRequired = resolveGlobalAlert({
    billing: { ...healthyBilling, ai_paused: true, ai_paused_reason: "plan_required" },
    teamSlug: "acme",
    routeName: "project-settings",
  })
  assert.equal(planRequired.key, "plan_required")
  assert.equal(planRequired.severity, "warn")
  assert.deepEqual(
    planRequired.actions.map((action) => action.to.name),
    ["team-billing", "team-settings"],
  )

  const spendPaused = resolveGlobalAlert({
    billing: { ...healthyBilling, ai_paused: true, ai_paused_reason: "spend_paused" },
    teamSlug: "acme",
    routeName: "project-translations",
  })
  assert.equal(spendPaused.key, "spend_paused")
  assert.equal(spendPaused.severity, "warn")
  assert.deepEqual(spendPaused.actions, [])

  const exhausted = resolveGlobalAlert({
    billing: { ...healthyBilling, ai_paused: true, ai_paused_reason: "insufficient_credit" },
    teamSlug: "acme",
    routeName: "project-translations",
  })
  assert.equal(exhausted.key, "insufficient_credit")
  assert.equal(exhausted.severity, "warn")
  assert.deepEqual(exhausted.actions, [
    { label: "Add credit", to: { name: "team-billing", params: { teamSlug: "acme" } } },
  ])

  const lowCredit = resolveGlobalAlert({
    billing: { ...healthyBilling, credit_low: true, credit_balance_usd_micros: 1_250_000 },
    teamSlug: "acme",
    routeName: "project-translations",
  })
  assert.equal(lowCredit.key, "credit_low")
  assert.equal(lowCredit.severity, "warn")
  assert.match(lowCredit.message, /\$1\.25/)
  assert.deepEqual(lowCredit.actions, [
    { label: "Add credit", to: { name: "team-billing", params: { teamSlug: "acme" } } },
  ])
})

await test("generic ai_paused fallback and missing or invalid downgrade dates degrade cleanly", () => {
  for (const reason of [null, "unexpected_future_reason"]) {
    const ownerPaused = resolveGlobalAlert({
      billing: { ...healthyBilling, ai_paused: true, ai_paused_reason: reason },
      teamSlug: "acme",
      routeName: "project-translations",
    })
    assert.equal(ownerPaused.key, "ai_paused")
    assert.equal(ownerPaused.severity, "warn")
    assert.deepEqual(ownerPaused.actions, [
      { label: "Open billing", to: { name: "team-billing", params: { teamSlug: "acme" } } },
    ])

    const memberPaused = resolveGlobalAlert({
      billing: { ...healthyBilling, can_manage: false, ai_paused: true, ai_paused_reason: reason },
      teamSlug: "acme",
      routeName: "project-translations",
    })
    assert.equal(memberPaused.key, "ai_paused")
    assert.deepEqual(memberPaused.actions, [])
    assert.match(memberPaused.message, /the team owner/)
  }

  for (const badDate of [null, "not-a-date"]) {
    const memberCanceled = resolveGlobalAlert({
      billing: {
        ...healthyBilling,
        can_manage: false,
        payment_failed: true,
        subscription_status: "canceled",
        payment_failed_downgrade_at: badDate,
      },
      teamSlug: "acme",
      routeName: "project-translations",
    })
    assert.equal(memberCanceled.key, "payment_failed_canceled")
    assert.match(memberCanceled.message, /Ask the team owner to restart Cloud\./)
    assert.doesNotMatch(memberCanceled.message, /Invalid Date|Free on/)

    const ownerFailed = resolveGlobalAlert({
      billing: {
        ...healthyBilling,
        payment_failed: true,
        subscription_status: "past_due",
        payment_failed_downgrade_at: badDate,
      },
      teamSlug: "acme",
      routeName: "project-translations",
    })
    assert.equal(ownerFailed.key, "payment_failed")
    assert.doesNotMatch(ownerFailed.message, /Invalid Date|stays unpaid on/)
  }
})

await test("never-had-credit stays local and credit_low is hidden for non-owners", () => {
  const neverHadCredit = resolveGlobalAlert({
    billing: {
      ...healthyBilling,
      ai_paused: true,
      ai_paused_reason: "insufficient_credit",
      credit_transactions: [],
    },
    teamSlug: "acme",
    routeName: "project-translations",
  })
  assert.equal(neverHadCredit, null)

  const memberLowCredit = resolveGlobalAlert({
    billing: {
      ...healthyBilling,
      can_manage: false,
      credit_low: true,
      credit_balance_usd_micros: 500_000,
    },
    teamSlug: "acme",
    routeName: "project-translations",
  })
  assert.equal(memberLowCredit, null)
})

await test("non-owners get owner-directed wording without owner action links", () => {
  const cases = [
    { payment_failed: true, subscription_status: "canceled", ai_paused: true, ai_paused_reason: "payment_failed" },
    { payment_failed: true, subscription_status: "past_due", ai_paused: true, ai_paused_reason: "payment_failed" },
    { ai_paused: true, ai_paused_reason: "key_rejected" },
    { ai_paused: true, ai_paused_reason: "plan_required" },
    { ai_paused: true, ai_paused_reason: "insufficient_credit" },
  ]
  for (const state of cases) {
    const alert = resolveGlobalAlert({
      billing: { ...healthyBilling, ...state, can_manage: false },
      teamSlug: "acme",
      routeName: "project-translations",
    })
    assert.ok(alert)
    assert.deepEqual(alert.actions, [])
    assert.match(alert.message, /the team owner/i)
  }

  const memberSpendPaused = resolveGlobalAlert({
    billing: { ...healthyBilling, can_manage: false, ai_paused: true, ai_paused_reason: "spend_paused" },
    teamSlug: "acme",
    routeName: "project-translations",
  })
  assert.equal(memberSpendPaused.key, "spend_paused")
  assert.deepEqual(memberSpendPaused.actions, [])
  assert.doesNotMatch(memberSpendPaused.message, /team owner/i)
})

await test("target pages suppress duplicate alerts while keeping unrelated alerts visible", () => {
  assert.equal(
    resolveGlobalAlert({
      billing: { ...healthyBilling, payment_failed: true, ai_paused: true, ai_paused_reason: "payment_failed" },
      teamSlug: "acme",
      routeName: "team-billing",
    }),
    null,
  )
  assert.equal(
    resolveGlobalAlert({
      billing: { ...healthyBilling, ai_paused: true, ai_paused_reason: "key_rejected" },
      teamSlug: "acme",
      routeName: "team-settings",
      section: "ai-key",
    }),
    null,
  )
  assert.equal(
    resolveGlobalAlert({
      billing: { ...healthyBilling, ai_paused: true, ai_paused_reason: "plan_required" },
      teamSlug: "acme",
      routeName: "team-settings",
      section: "ai-key",
    }),
    null,
  )
  const keyAlertOnGeneral = resolveGlobalAlert({
    billing: { ...healthyBilling, ai_paused: true, ai_paused_reason: "key_rejected" },
    teamSlug: "acme",
    routeName: "team-settings",
  })
  assert.equal(keyAlertOnGeneral?.key, "key_rejected")
  const paymentOnAiKey = resolveGlobalAlert({
    billing: { ...healthyBilling, payment_failed: true, ai_paused: true, ai_paused_reason: "payment_failed" },
    teamSlug: "acme",
    routeName: "team-settings",
    section: "ai-key",
  })
  assert.equal(paymentOnAiKey?.key, "payment_failed")
})

await test("TeamStatusBanner renders non-dismissible error and warn regions and isolates team state", async (context) => {
  const vite = await createServer({
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
  })
  context.after(() => vite.close())

  const { default: TeamStatusBanner } = await vite.ssrLoadModule("/src/modules/billing/components/TeamStatusBanner.vue")
  const { default: useAuthStore } = await vite.ssrLoadModule("/src/modules/auth/stores/auth.ts")
  const { default: useTeamsStore } = await vite.ssrLoadModule("/src/modules/teams/stores/teams.ts")
  const { invalidateTeamBillingStatus } = await vite.ssrLoadModule("/src/modules/billing/logic/useTeamBillingStatus.ts")

  const renderBanner = async ({ billingByTeam, path, currentTeamSlug = "acme", billingEnabled = true }) => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const authStore = useAuthStore(pinia)
    authStore.user = { id: "u1", name: "Paul", email: "paul@example.com", billing_enabled: billingEnabled }
    const teamsStore = useTeamsStore(pinia)
    teamsStore.currentTeamSlug = currentTeamSlug

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    for (const [slug, billing] of Object.entries(billingByTeam ?? {})) {
      queryClient.setQueryData(["billing", slug], billing)
    }

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { name: "dashboard", path: "/dashboard", component: { render: () => null } },
        { name: "team-billing", path: "/t/:teamSlug/billing", component: { render: () => null } },
        { name: "team-settings", path: "/t/:teamSlug/settings", component: { render: () => null } },
        {
          name: "project-translations",
          path: "/t/:teamSlug/p/:projectSlug/translations",
          component: { render: () => null },
        },
      ],
    })
    await router.push(path)
    await router.isReady()

    const app = createSSRApp({ render: () => h(TeamStatusBanner) })
    app.use(pinia)
    app.use(router)
    app.use(VueQueryPlugin, { queryClient })
    return renderToString(app)
  }

  const errorHtml = await renderBanner({
    billingByTeam: { acme: { ...healthyBilling, ai_paused: true, ai_paused_reason: "key_rejected" } },
    path: "/t/acme/p/web/translations",
  })
  assert.match(errorHtml, /role="region"/)
  assert.match(errorHtml, /aria-label="Team status"/)
  assert.doesNotMatch(errorHtml, /role="alert"|role="status"/)
  assert.match(errorHtml, /class="team-status-banner error"/)
  assert.match(errorHtml, /href="\/t\/acme\/settings\?section=ai-key"/)
  assert.match(errorHtml, /Replace or remove key →/)

  const keyAlertAt = (path) =>
    renderBanner({
      billingByTeam: { acme: { ...healthyBilling, ai_paused: true, ai_paused_reason: "key_rejected" } },
      path,
    })
  assert.match(await keyAlertAt("/t/acme/settings"), /team-status-banner/)
  assert.doesNotMatch(await keyAlertAt("/t/acme/settings?section=ai-key"), /team-status-banner/)
  assert.doesNotMatch(errorHtml, /<button/)

  const warnHtml = await renderBanner({
    billingByTeam: { acme: { ...healthyBilling, credit_low: true, credit_balance_usd_micros: 1_500_000 } },
    path: "/t/acme/p/web/translations",
  })
  assert.match(warnHtml, /role="region"/)
  assert.match(warnHtml, /class="team-status-banner warn"/)
  assert.match(warnHtml, /\$1\.50/)
  assert.match(warnHtml, /href="\/t\/acme\/billing"/)
  assert.doesNotMatch(warnHtml, /<button/)

  const billingPageHtml = await renderBanner({
    billingByTeam: {
      acme: { ...healthyBilling, payment_failed: true, ai_paused: true, ai_paused_reason: "payment_failed" },
    },
    path: "/t/acme/billing",
  })
  assert.doesNotMatch(billingPageHtml, /team-status-banner/)

  const selfHostedHtml = await renderBanner({
    billingByTeam: { acme: { ...healthyBilling, payment_failed: true } },
    path: "/t/acme/p/web/translations",
    billingEnabled: false,
  })
  assert.doesNotMatch(selfHostedHtml, /team-status-banner/)

  // Route slug that differs from currentTeamSlug must not show a banner
  const mismatchedTeamHtml = await renderBanner({
    billingByTeam: {
      acme: { ...healthyBilling, payment_failed: true },
      beta: { ...healthyBilling, ai_paused: true, ai_paused_reason: "key_rejected" },
    },
    path: "/t/beta/p/web/translations",
    currentTeamSlug: "acme",
  })
  assert.doesNotMatch(mismatchedTeamHtml, /team-status-banner/)

  // Team switching displays only the active team's cached status
  const switchedTeamHtml = await renderBanner({
    billingByTeam: {
      acme: { ...healthyBilling, payment_failed: true },
      beta: healthyBilling,
    },
    path: "/t/beta/p/web/translations",
    currentTeamSlug: "beta",
  })
  assert.doesNotMatch(switchedTeamHtml, /team-status-banner/)

  // Canceling before invalidating prevents an in-flight pre-mutation fetch from poisoning the cache
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const stale = Promise.withResolvers()
  let aborted = false
  const staleFetch = queryClient.fetchQuery({
    queryKey: ["billing", "acme"],
    staleTime: 60_000,
    queryFn: ({ signal }) => {
      signal.addEventListener("abort", () => {
        aborted = true
      })
      return stale.promise
    },
  })
  await invalidateTeamBillingStatus(queryClient, "acme")
  assert.equal(aborted, true)
  stale.resolve({ ...healthyBilling, ai_paused: true, ai_paused_reason: "key_rejected" })
  await staleFetch.catch(() => {})
  assert.equal(queryClient.getQueryData(["billing", "acme"]), undefined)
})

await test("auth logout and session expiry clear cached billing queries from the shared QueryClient", async (context) => {
  const vite = await createServer({
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
  })
  context.after(() => vite.close())

  const { default: queryClient } = await vite.ssrLoadModule("/src/queryClient.ts")
  const { default: useAuthStore } = await vite.ssrLoadModule("/src/modules/auth/stores/auth.ts")

  const pinia = createPinia()
  setActivePinia(pinia)
  const authStore = useAuthStore(pinia)
  authStore.user = { id: "u1", name: "Paul", email: "paul@example.com", billing_enabled: true }
  queryClient.setQueryData(["billing", "acme"], { ...healthyBilling, payment_failed: true })
  assert.ok(queryClient.getQueryData(["billing", "acme"]))

  // Even when logout HTTP fails in Node without a backend, finally clears user and query cache
  const originalWarn = console.warn
  console.warn = () => {}
  try {
    await authStore.logout()
  } finally {
    console.warn = originalWarn
  }
  assert.equal(authStore.user, null)
  assert.equal(queryClient.getQueryData(["billing", "acme"]), undefined)

  // Session expiry during fetchUser also clears cached billing data
  authStore.user = { id: "u2", name: "Alex", email: "alex@example.com", billing_enabled: true }
  queryClient.setQueryData(["billing", "acme"], { ...healthyBilling, credit_low: true })
  await authStore.fetchUser()
  assert.equal(authStore.user, null)
  assert.equal(queryClient.getQueryData(["billing", "acme"]), undefined)
})
