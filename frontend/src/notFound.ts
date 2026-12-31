type NotFoundKind = "page" | "team" | "project"

interface NotFoundCopy {
  code: string
  pageTitle: string
  title: string
  description: string
}

interface NotFoundAction {
  id: "dashboard" | "teams" | "team-projects" | "login" | "back"
  label: string
  icon: string
  to?: string | { name: string; params: Record<string, string> }
  severity?: "secondary"
  outlined?: boolean
}

interface NotFoundActionOptions {
  kind: NotFoundKind
  authenticated: boolean
  teamSlug?: string
  canGoBack: boolean
}

interface TeamLookupState {
  routeTeamSlug?: string
  loaded: boolean
  isLoading?: boolean
  error?: string
  teams: { slug: string }[]
}

interface ProjectLookupState {
  isUnknownTeam: boolean
  routeTeamSlug?: string
  routeProjectSlug?: string
  currentTeamSlug?: string
  projectsTeamSlug?: string
  isLoading: boolean
  error?: string
  projects: { slug: string }[]
  revalidatedProjectKey: string | null
}

interface TeamFetchCheck {
  routeMetaAuth: unknown
  routeName: unknown
  fromName: unknown
  isAuthenticated: boolean
  routeTeamSlug?: string
  teamsLoaded: boolean
  teams: { slug: string }[]
}

const projectLookupKey = (teamSlug: string, projectSlug: string): string => `${teamSlug}:${projectSlug}`

const notFoundCopy = (kind: NotFoundKind): NotFoundCopy => {
  if (kind === "team") {
    return {
      code: "404",
      pageTitle: "Not found",
      title: "Team not found",
      description: "This team doesn't exist or you don't have access to it.",
    }
  }
  if (kind === "project") {
    return {
      code: "404",
      pageTitle: "Not found",
      title: "Project not found",
      description: "This project doesn't exist in this team or may have been deleted.",
    }
  }
  return {
    code: "404",
    pageTitle: "Not found",
    title: "Page not found",
    description: "The page you're looking for doesn't exist or may have been moved.",
  }
}

const notFoundActions = (options: NotFoundActionOptions): NotFoundAction[] => {
  const actions: NotFoundAction[] = []

  if (options.authenticated) {
    actions.push({
      id: "dashboard",
      label: "Go to Dashboard",
      icon: "pi pi-home",
      to: "/dashboard",
    })
    if (options.kind === "team") {
      actions.push({
        id: "teams",
        label: "View Teams",
        icon: "pi pi-users",
        to: "/teams",
        severity: "secondary",
      })
    } else if (options.kind === "project" && options.teamSlug) {
      actions.push({
        id: "team-projects",
        label: "View Projects",
        icon: "pi pi-folder",
        to: {
          name: "team-projects",
          params: {
            teamSlug: options.teamSlug,
          },
        },
        severity: "secondary",
      })
    }
  } else {
    actions.push({
      id: "login",
      label: "Sign in",
      icon: "pi pi-sign-in",
      to: "/login",
    })
  }

  if (options.canGoBack) {
    actions.push({
      id: "back",
      label: "Go back",
      icon: "pi pi-arrow-left",
      severity: "secondary",
      outlined: true,
    })
  }

  return actions
}

const hasInAppBackHistory = (historyState: unknown = globalThis.history?.state): boolean => {
  if (!historyState || typeof historyState !== "object") {
    return false
  }
  const { back } = historyState as { back?: unknown }
  return typeof back === "string" && back.length > 0
}

const isRememberedProjectNavigation = (historyState: unknown = globalThis.history?.state): boolean => {
  if (!historyState || typeof historyState !== "object") {
    return false
  }
  const { rememberedProject } = historyState as { rememberedProject?: unknown }
  return rememberedProject === true
}

const hasTeamLoadError = (state: TeamLookupState): boolean =>
  Boolean(state.routeTeamSlug) &&
  Boolean(state.error) &&
  (!state.loaded || !state.teams.some((team) => team.slug === state.routeTeamSlug))

const isLoadingTeamRoute = (state: TeamLookupState): boolean =>
  Boolean(state.routeTeamSlug) &&
  !state.error &&
  (!state.loaded || (Boolean(state.isLoading) && !state.teams.some((team) => team.slug === state.routeTeamSlug)))

const isUnknownTeamRoute = (state: TeamLookupState): boolean =>
  Boolean(state.routeTeamSlug) &&
  state.loaded &&
  !state.isLoading &&
  !state.error &&
  !state.teams.some((team) => team.slug === state.routeTeamSlug)

const routeProjectSlugForActiveTeam = (
  routeTeamSlug: string | undefined,
  activeTeamSlug: string | undefined,
  routeProjectSlug: string | undefined,
): string | null => (routeTeamSlug && routeTeamSlug === activeTeamSlug ? (routeProjectSlug ?? null) : null)

const isMissingLoadedProject = (state: Omit<ProjectLookupState, "revalidatedProjectKey">): boolean => {
  if (state.isUnknownTeam || !state.routeTeamSlug || !state.routeProjectSlug) {
    return false
  }
  if (
    state.isLoading ||
    Boolean(state.error) ||
    state.currentTeamSlug !== state.routeTeamSlug ||
    state.projectsTeamSlug !== state.routeTeamSlug
  ) {
    return false
  }
  return !state.projects.some((project) => project.slug === state.routeProjectSlug)
}

const shouldRevalidateMissingProject = (state: ProjectLookupState): boolean => {
  if (!isMissingLoadedProject(state) || !state.routeTeamSlug || !state.routeProjectSlug) {
    return false
  }
  return state.revalidatedProjectKey !== projectLookupKey(state.routeTeamSlug, state.routeProjectSlug)
}

const isUnknownProjectRoute = (state: ProjectLookupState): boolean => {
  if (!isMissingLoadedProject(state) || !state.routeTeamSlug || !state.routeProjectSlug) {
    return false
  }
  return state.revalidatedProjectKey === projectLookupKey(state.routeTeamSlug, state.routeProjectSlug)
}

const shouldSyncTeamsForRoute = (routeMetaAuth: unknown, routeName: unknown, isAuthenticated: boolean): boolean =>
  Boolean(routeMetaAuth) || (isAuthenticated && routeName === "not-found")

const shouldFetchTeamsForNavigation = (check: TeamFetchCheck): boolean => {
  if (!shouldSyncTeamsForRoute(check.routeMetaAuth, check.routeName, check.isAuthenticated)) {
    return false
  }
  if (!check.teamsLoaded || check.fromName === "invitation-accept") {
    return true
  }
  return Boolean(check.routeTeamSlug) && !check.teams.some((team) => team.slug === check.routeTeamSlug)
}

export {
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
}
export type { NotFoundAction, NotFoundCopy, NotFoundKind }
