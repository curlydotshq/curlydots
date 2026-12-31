import { computed } from "vue"
import { useRoute } from "vue-router"

/**
 * Composable to extract team and project context from current route.
 * Used to determine which team/project is currently active based on URL.
 */
const useTeamContext = () => {
  const route = useRoute()

  const teamSlug = computed(() => {
    const slug = route.params.teamSlug
    return typeof slug === "string" ? slug : undefined
  })

  const projectSlug = computed(() => {
    const slug = route.params.projectSlug
    return typeof slug === "string" ? slug : undefined
  })

  const isTeamContext = computed(() => teamSlug.value !== null)
  const isProjectContext = computed(() => projectSlug.value !== null)

  return {
    teamSlug,
    projectSlug,
    isTeamContext,
    isProjectContext,
  }
}

export default useTeamContext
