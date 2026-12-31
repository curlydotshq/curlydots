import { createMemoryHistory, createRouter, createWebHistory } from "vue-router"
import type { RouteRecordRaw } from "vue-router"

import { backendUrl } from "./api"
import NotFoundPage from "./components/NotFoundPage.vue"
// Layouts
import AppLayout from "./layouts/AppLayout.vue"
import AuthLayout from "./layouts/AuthLayout.vue"
import AiUsagePage from "./modules/aiUsage/pages/AiUsagePage.vue"
import { superadminRedirect } from "./modules/auth/access"
import ConnectAccount from "./modules/auth/ConnectAccount.vue"
import ForgotPassword from "./modules/auth/ForgotPassword.vue"
import { localPath } from "./modules/auth/logic/postLogin"
// Auth pages
import Login from "./modules/auth/Login.vue"
import ResetPassword from "./modules/auth/ResetPassword.vue"
import Signup from "./modules/auth/Signup.vue"
import useAuthStore from "./modules/auth/stores/auth"
import TwoFactorChallenge from "./modules/auth/TwoFactorChallenge.vue"
import BenchmarksPage from "./modules/benchmarks/pages/BenchmarksPage.vue"
import BillingPage from "./modules/billing/pages/BillingPage.vue"
import { isBillingDisabled } from "./modules/billing/logic/contractLinks"
import ContractConfirmPage from "./modules/billing/pages/ContractConfirmPage.vue"
import ContractDeclarationPage from "./modules/billing/pages/ContractDeclarationPage.vue"
import CliPairPage from "./modules/cli/pages/CliPairPage.vue"
import DashboardPage from "./modules/dashboard/pages/DashboardPage.vue"
import TeamLogsPage from "./modules/logs/pages/TeamLogsPage.vue"
import ProjectSettingsPage from "./modules/projects/pages/ProjectSettingsPage.vue"
import ProjectsPage from "./modules/projects/pages/ProjectsPage.vue"
import ApiTokensPage from "./modules/settings/pages/ApiTokensPage.vue"
import ProfileSettingsPage from "./modules/settings/pages/ProfileSettingsPage.vue"
import useTeamsStore from "./modules/teams"
import InvitationAcceptPage from "./modules/teams/pages/InvitationAcceptPage.vue"
import TeamMembersPage from "./modules/teams/pages/TeamMembersPage.vue"
import TeamSettingsPage from "./modules/teams/pages/TeamSettingsPage.vue"
// Teams & Projects pages
import TeamsPage from "./modules/teams/pages/TeamsPage.vue"
import GlossaryPage from "./modules/translations/pages/GlossaryPage.vue"
import QuestionsPage from "./modules/translations/pages/QuestionsPage.vue"
import TranslationsPage from "./modules/translations/pages/TranslationsPage.vue"
import UsagePage from "./modules/usage/pages/UsagePage.vue"
import { shouldFetchTeamsForNavigation, shouldSyncTeamsForRoute } from "./notFound"

declare module "vue-router" {
  interface RouteMeta {
    superadmin?: boolean
    /** Exists only where billing is enabled */
    billing?: boolean
  }
}

const routes: RouteRecordRaw[] = [
  // Redirect root to login or dashboard based on auth state
  {
    path: "/",
    redirect: "/login",
  },
  {
    path: "/invitations/:uuid",
    component: AuthLayout,
    children: [
      {
        name: "invitation-accept",
        path: "",
        component: InvitationAcceptPage,
      },
    ],
  },

  // Withdrawal and cancellation must stay reachable without login (§ 356a, § 312k BGB)
  {
    path: "/withdraw",
    component: AuthLayout,
    meta: { billing: true },
    children: [
      { name: "contract-withdraw", path: "", component: ContractDeclarationPage, props: { type: "withdraw" } },
    ],
  },
  {
    path: "/cancel-contracts",
    component: AuthLayout,
    meta: { billing: true },
    children: [{ name: "contract-cancel", path: "", component: ContractDeclarationPage, props: { type: "cancel" } }],
  },
  {
    path: "/contracts/confirm",
    component: AuthLayout,
    meta: { billing: true },
    children: [{ name: "contract-confirm", path: "", component: ContractConfirmPage }],
  },

  // Guest-only routes (redirect to dashboard if authenticated)
  {
    path: "/login",
    component: AuthLayout,
    meta: {
      guest: true,
    },
    children: [
      {
        name: "login",
        path: "",
        component: Login,
      },
    ],
  },
  {
    path: "/connect-account",
    component: AuthLayout,
    meta: {
      guest: true,
    },
    children: [
      {
        name: "connect-account",
        path: "",
        component: ConnectAccount,
      },
    ],
  },
  {
    path: "/two-factor-challenge",
    component: AuthLayout,
    meta: {
      guest: true,
    },
    children: [
      {
        name: "two-factor-challenge",
        path: "",
        component: TwoFactorChallenge,
      },
    ],
  },
  {
    path: "/signup",
    component: AuthLayout,
    meta: {
      guest: true,
    },
    children: [
      {
        name: "signup",
        path: "",
        component: Signup,
      },
    ],
  },
  {
    path: "/forgot-password",
    component: AuthLayout,
    meta: {
      guest: true,
    },
    children: [
      {
        name: "forgot-password",
        path: "",
        component: ForgotPassword,
      },
    ],
  },
  {
    path: "/reset-password",
    component: AuthLayout,
    meta: {
      guest: true,
    },
    children: [
      {
        name: "reset-password",
        path: "",
        component: ResetPassword,
      },
    ],
  },

  // The link in the verification email, which the API handles once the user is signed in
  {
    name: "verify-email",
    path: "/email/verify/:id/:hash",
    meta: {
      auth: true,
    },
    children: [],
    beforeEnter: (to) => {
      globalThis.location.replace(backendUrl(to.fullPath.slice(1)))
      return false
    },
  },

  // Protected routes with AppLayout
  {
    path: "/",
    component: AppLayout,
    meta: {
      auth: true,
    },
    children: [
      {
        name: "cli-pair",
        path: "cli/pair",
        component: CliPairPage,
        meta: {
          hideSidebarAndHeader: true,
        },
      },
      {
        name: "dashboard",
        path: "dashboard",
        component: DashboardPage,
      },
      {
        name: "teams",
        path: "teams",
        component: TeamsPage,
      },
      {
        name: "settings-api-tokens",
        path: "settings/api-tokens",
        component: ApiTokensPage,
      },
      {
        name: "admin-ai-usage",
        path: "admin/ai-usage",
        component: AiUsagePage,
        meta: {
          superadmin: true,
        },
      },
      {
        name: "settings-profile",
        path: "settings/profile",
        component: ProfileSettingsPage,
      },
    ],
  },

  // Team-scoped routes
  {
    path: "/t/:teamSlug",
    component: AppLayout,
    meta: {
      auth: true,
    },
    children: [
      {
        path: "",
        redirect: (to) => ({
          name: "team-projects",
          params: {
            teamSlug: to.params.teamSlug,
          },
        }),
      },
      {
        name: "team-projects",
        path: "projects",
        component: ProjectsPage,
      },
      {
        name: "team-members",
        path: "members",
        component: TeamMembersPage,
      },
      {
        name: "team-usage",
        path: "usage",
        component: UsagePage,
      },
      {
        name: "team-logs",
        path: "logs/:section?",
        component: TeamLogsPage,
      },
      {
        name: "team-billing",
        path: "billing",
        component: BillingPage,
        meta: { billing: true },
      },
      {
        name: "team-settings",
        path: "settings",
        component: TeamSettingsPage,
      },
      {
        path: "ai-key",
        redirect: (to) => ({ name: "team-settings", params: to.params, query: { section: "ai-key" } }),
      },
      {
        name: "team-benchmarks",
        path: "benchmarks",
        component: BenchmarksPage,
        meta: {
          superadmin: true,
        },
      },
      {
        path: "p/:projectSlug",
        redirect: (to) => ({
          name: "project-translations",
          params: {
            teamSlug: to.params.teamSlug,
            projectSlug: to.params.projectSlug,
          },
        }),
      },
      {
        name: "project-translations",
        path: "p/:projectSlug/translations",
        component: TranslationsPage,
      },
      {
        name: "project-questions",
        path: "p/:projectSlug/questions",
        component: QuestionsPage,
      },
      {
        name: "project-glossary",
        path: "p/:projectSlug/glossary",
        component: GlossaryPage,
      },
      {
        name: "project-settings",
        path: "p/:projectSlug/settings",
        component: ProjectSettingsPage,
      },
    ],
  },
  {
    name: "not-found",
    path: "/:pathMatch(.*)*",
    component: NotFoundPage,
  },
]

const router = createRouter({
  history: typeof window === "undefined" ? createMemoryHistory() : createWebHistory(),
  routes,
})

// Track if we've attempted to restore the session
let sessionRestored = false
let pendingChecked = false

// Navigation guard for authentication and team sync
router.beforeEach(async (to, from, next) => {
  const authStore = useAuthStore()
  const teamsStore = useTeamsStore()

  // On first navigation, try to restore the session
  if (!sessionRestored) {
    sessionRestored = true
    await authStore.fetchUser()
  }

  // A pending invitation replaces only the default landing page, never a page the user asked for
  const target = to.meta.guest ? localPath(to.query.redirect) : null
  const isDefaultLanding = to.name === "dashboard" || (to.meta.guest && to.name !== "reset-password" && !target)

  if (authStore.isAuthenticated && !pendingChecked && isDefaultLanding) {
    pendingChecked = true
    const pending = await authStore.checkPendingInvitation()
    if (pending) {
      return next(`/invitations/${pending.uuid}?token=${encodeURIComponent(pending.token)}`)
    }
  }

  const { isAuthenticated } = authStore

  // Guest-only routes: redirect to dashboard if already authenticated.
  // Password links stay reachable, because users without a password open them from settings.
  if (to.meta.guest && isAuthenticated && to.name !== "reset-password") {
    return next(target ?? "/dashboard")
  }

  // Protected routes: redirect to login if not authenticated
  if (to.meta.auth && !isAuthenticated) {
    return next({
      path: "/login",
      query: {
        redirect: to.fullPath,
      },
    })
  }

  if (to.meta.billing && (await isBillingDisabled())) {
    return next({ name: "not-found", params: { pathMatch: to.path.slice(1).split("/") }, replace: true })
  }

  const superadminTarget = superadminRedirect(to.meta, authStore.user)
  if (superadminTarget) {
    return next(superadminTarget)
  }

  if (
    shouldFetchTeamsForNavigation({
      routeMetaAuth: to.meta.auth,
      routeName: to.name,
      fromName: from.name,
      isAuthenticated,
      routeTeamSlug: typeof to.params.teamSlug === "string" ? to.params.teamSlug : undefined,
      teamsLoaded: teamsStore.loaded,
      teams: teamsStore.teams,
    })
  ) {
    await teamsStore.fetchTeams()
  }

  next()
})

router.afterEach((to, _from, failure) => {
  if (!failure && shouldSyncTeamsForRoute(to.meta.auth, to.name, useAuthStore().isAuthenticated)) {
    useTeamsStore().syncFromRoute(typeof to.params.teamSlug === "string" ? to.params.teamSlug : null)
  }
})

export { routes }
export default router
