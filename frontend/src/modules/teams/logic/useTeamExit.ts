import { useQueryClient } from "@tanstack/vue-query"
import { useRouter } from "vue-router"

import useProjectsStore from "../../projects/stores/projects"
import useTeamsStore from "../stores/teams"

/**
 * Takes the user out of a team they left or deleted: to the projects of another team,
 * or to the team list when none is left. The team is forgotten only after leaving its
 * pages, which would otherwise show that it does not exist.
 */
const useTeamExit = () => {
  const router = useRouter()
  const queryClient = useQueryClient()
  const teamsStore = useTeamsStore()
  const projectsStore = useProjectsStore()

  return async (teamSlug: string): Promise<void> => {
    if (router.currentRoute.value.params.teamSlug === teamSlug) {
      const next = teamsStore.teams.find((team) => team.slug !== teamSlug)
      await router.replace(next ? { name: "team-projects", params: { teamSlug: next.slug } } : { name: "teams" })
    }
    teamsStore.forgetTeam(teamSlug)
    projectsStore.forgetTeam(teamSlug)
    queryClient.removeQueries({ predicate: ({ queryKey }) => queryKey[1] === teamSlug })
    void queryClient.invalidateQueries({ queryKey: ["dashboard"] })
  }
}

export default useTeamExit
