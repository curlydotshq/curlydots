const projectTarget = (routeName: unknown, teamSlug: string, projectSlug: string) => ({
  name: routeName === "project-settings" ? "project-settings" : "project-translations",
  params: {
    teamSlug,
    projectSlug,
  },
})

const teamTarget = (routeName: unknown, teamSlug: string, rememberedProject?: string) => {
  if (
    routeName === "team-members" ||
    routeName === "team-benchmarks" ||
    routeName === "team-projects" ||
    routeName === "team-usage" ||
    routeName === "team-logs" ||
    routeName === "team-billing" ||
    routeName === "team-settings" ||
    routeName === "team-benchmarks" ||
    routeName === "team-projects"
  ) {
    return {
      name: routeName,
      params: {
        teamSlug,
      },
    }
  }
  return rememberedProject
    ? projectTarget(null, teamSlug, rememberedProject)
    : {
        name: "team-projects",
        params: {
          teamSlug,
        },
      }
}

const matchingProjects = <
  Item extends {
    name: string
    slug: string
  },
>(
  projects: Item[],
  query: string,
): Item[] => {
  const term = query.trim().toLowerCase()
  return projects.filter(({ name, slug }) => name.toLowerCase().includes(term) || slug.toLowerCase().includes(term))
}

export { projectTarget, teamTarget, matchingProjects }
