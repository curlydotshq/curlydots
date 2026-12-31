<template>
  <div class="app-layout">
    <!-- Sidebar -->
    <!-- Remount when switching desktop/mobile so a half-finished drawer transition cannot leave an empty mask behind -->
    <AppSidebar
      v-if="showSidebarAndHeader"
      :key="isMobile ? 'mobile-sidebar' : 'desktop-sidebar'"
      :visible="sidebarVisible"
      :modal="sidebarModal"
      @switch-project="openSwitcher"
      @create-team="openTeamCreator"
      @create-project="openProjectCreator"
      @update:visible="onSidebarVisibleChange"
    />

    <!-- Main Content Area -->
    <div class="app-main" :class="{ 'sidebar-visible': showSidebarAndHeader && sidebarVisible && !isMobile }">
      <AppHeader
        v-if="showSidebarAndHeader"
        :show-menu-button="isMobile"
        :menu-open="mobileSidebarVisible"
        @menu-click="toggleSidebar"
        @switch-project="openSwitcher"
      />
      <main class="app-content">
        <slot>
          <div v-if="showTeamError" class="page-state" role="alert">
            <p>{{ teamsStore.error }}</p>
            <Button label="Retry" severity="secondary" @click="retryTeams" />
          </div>
          <p v-else-if="showTeamLoading" class="page-state" role="status">Loading team…</p>
          <NotFoundState v-else-if="isUnknownTeam" kind="team" authenticated :path="route.fullPath" />
          <NotFoundState
            v-else-if="isUnknownProject"
            kind="project"
            authenticated
            :path="route.fullPath"
            :team-slug="routeTeamSlug"
          />
          <RouterView
            v-else-if="!projectSlug || (routeTeamSlug === teamSlug && projectSlug === projectsStore.currentProjectSlug)"
            :key="route.name === 'project-settings' ? route.path : route.params.teamSlug?.toString()"
          />
          <div v-else-if="projectsStore.error" class="page-state" role="alert">
            <p>{{ projectsStore.error }}</p>
            <Button v-if="routeTeamSlug" label="Retry" severity="secondary" @click="retryProjects" />
          </div>
          <p v-else class="page-state" role="status">Loading project…</p>
        </slot>
      </main>
    </div>
    <ProjectSwitcherModal
      v-if="teamSlug"
      v-model:visible="switcherOpen"
      :team-slug="teamSlug"
      @create="openProjectCreator"
    />
    <CreateTeamModal v-model:visible="creatingTeam" @created="onTeamCreated" />
    <CreateProjectModal
      v-if="teamSlug"
      :key="teamSlug"
      v-model:visible="creatingProject"
      :team-slug="teamSlug"
      @created="onProjectCreated"
    />
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import { ref, computed, watch } from "vue"
import { useRoute, useRouter } from "vue-router"

import AppHeader from "../components/AppHeader.vue"
import AppSidebar from "../components/AppSidebar.vue"
import NotFoundState from "../components/NotFoundState.vue"
import ProjectSwitcherModal from "../components/ProjectSwitcherModal.vue"
import useIsMobile from "../composables/useIsMobile"
import useProjectsStore from "../modules/projects"
import CreateProjectModal from "../modules/projects/components/CreateProjectModal.vue"
import { projectTarget } from "../modules/projects/logic/navigation"
import useTeamsStore from "../modules/teams"
import CreateTeamModal from "../modules/teams/components/CreateTeamModal.vue"
import {
  hasTeamLoadError,
  isLoadingTeamRoute,
  isRememberedProjectNavigation,
  isUnknownProjectRoute,
  isUnknownTeamRoute,
  projectLookupKey,
  routeProjectSlugForActiveTeam,
  shouldRevalidateMissingProject,
} from "../notFound"

const route = useRoute()
const isMobile = useIsMobile()
const teamsStore = useTeamsStore()
const projectsStore = useProjectsStore()
const router = useRouter()
const teamSlug = computed(() => teamsStore.currentTeamSlug)
const routeTeamSlug = computed(() => (typeof route.params.teamSlug === "string" ? route.params.teamSlug : undefined))
const projectSlug = computed(() =>
  typeof route.params.projectSlug === "string" ? route.params.projectSlug : undefined,
)
const revalidatedProjectKey = ref<string | null>(null)
const teamLookupState = computed(() => ({
  routeTeamSlug: routeTeamSlug.value,
  loaded: teamsStore.loaded,
  isLoading: teamsStore.isLoading,
  error: teamsStore.error,
  teams: teamsStore.teams,
}))
const showTeamError = computed(() => hasTeamLoadError(teamLookupState.value))
const showTeamLoading = computed(() => isLoadingTeamRoute(teamLookupState.value))
const isUnknownTeam = computed(() => isUnknownTeamRoute(teamLookupState.value))
const projectLookupState = computed(() => ({
  isUnknownTeam: isUnknownTeam.value,
  routeTeamSlug: routeTeamSlug.value,
  routeProjectSlug: projectSlug.value,
  currentTeamSlug: teamSlug.value,
  projectsTeamSlug: projectsStore.teamSlug,
  isLoading: projectsStore.isLoading,
  error: projectsStore.error,
  projects: projectsStore.projects,
  revalidatedProjectKey: revalidatedProjectKey.value,
}))
const isUnknownProject = computed(() => isUnknownProjectRoute(projectLookupState.value))
const switcherOpen = ref(false)
const creatingProject = ref(false)
const creatingTeam = ref(false)
const showSidebarAndHeader = computed(() => route.meta.hideSidebarAndHeader !== true)

// Sidebar visibility state - only toggleable on mobile
const mobileSidebarVisible = ref(false)

// On desktop, sidebar is always visible. On mobile, it's a modal drawer
const sidebarModal = computed(() => isMobile.value)

// Sidebar is always visible on desktop, controlled by mobileSidebarVisible on mobile
const sidebarVisible = computed(() => {
  if (!showSidebarAndHeader.value) {
    return false
  }

  if (isMobile.value) {
    return mobileSidebarVisible.value
  }
  return true // Always visible on desktop
})

watch(
  teamSlug,
  (team) => {
    if (team) {
      if (team === routeTeamSlug.value && projectSlug.value) {
        revalidatedProjectKey.value = projectLookupKey(team, projectSlug.value)
      }
      void projectsStore.fetchProjects(team)
    }
  },
  {
    immediate: true,
  },
)

watch(
  [routeTeamSlug, projectSlug],
  ([routeTeam, project]) => {
    const expectedKey = routeTeam && project ? projectLookupKey(routeTeam, project) : null
    if (revalidatedProjectKey.value !== expectedKey) {
      revalidatedProjectKey.value = null
    }
  },
)

watch(
  [
    teamSlug,
    routeTeamSlug,
    projectSlug,
    () => projectsStore.isLoading,
  ],
  ([team, routeTeam, project, loading]) => {
    if (!team || loading || projectsStore.error || projectsStore.teamSlug !== team) {
      return
    }
    if (shouldRevalidateMissingProject(projectLookupState.value) && routeTeam && project) {
      revalidatedProjectKey.value = projectLookupKey(routeTeam, project)
      void projectsStore.fetchProjects(routeTeam)
      return
    }
    projectsStore.syncFromRoute(routeProjectSlugForActiveTeam(routeTeam, team, project))
    if (isUnknownProjectRoute(projectLookupState.value) && routeTeam && isRememberedProjectNavigation()) {
      void router.replace({
        name: "team-projects",
        params: {
          teamSlug: routeTeam,
        },
      })
    }
  },
  {
    immediate: true,
  },
)

const retryTeams = async () => {
  await teamsStore.fetchTeams()
  if (teamsStore.loaded) {
    teamsStore.syncFromRoute(routeTeamSlug.value ?? null)
  }
}

const retryProjects = () => {
  if (!routeTeamSlug.value) {
    return
  }
  revalidatedProjectKey.value = projectSlug.value
    ? projectLookupKey(routeTeamSlug.value, projectSlug.value)
    : null
  void projectsStore.fetchProjects(routeTeamSlug.value)
}

const openSwitcher = () => {
  mobileSidebarVisible.value = false
  switcherOpen.value = true
}

const openTeamCreator = () => {
  mobileSidebarVisible.value = false
  creatingTeam.value = true
}

const openProjectCreator = () => {
  mobileSidebarVisible.value = false
  switcherOpen.value = false
  creatingProject.value = true
}

const onTeamCreated = (slug: string) =>
  router.push({
    name: "team-projects",
    params: {
      teamSlug: slug,
    },
  })
const onProjectCreated = (slug: string) => {
  if (teamSlug.value) {
    void router.push(projectTarget(null, teamSlug.value, slug))
  }
}

watch(isMobile, () => {
  mobileSidebarVisible.value = false
})

watch(
  () => route.path,
  () => {
    mobileSidebarVisible.value = false
    switcherOpen.value = false
    creatingTeam.value = false
    creatingProject.value = false
  },
)

const toggleSidebar = () => {
  mobileSidebarVisible.value = !mobileSidebarVisible.value
}

const onSidebarVisibleChange = (value: boolean) => {
  if (isMobile.value) {
    mobileSidebarVisible.value = value
  }
}
</script>

<style scoped>
.app-layout {
  display: flex;
  min-height: 100vh;
  background-color: var(--p-surface-950);
}

.app-main {
  flex: 1;
  display: flex;
  flex-direction: column;
  min-width: 0;
  transition: margin-left 0.2s ease;
}

/* On desktop, offset main content when sidebar is visible */
.app-main.sidebar-visible {
  margin-left: 300px;
}

.app-content {
  flex: 1;
  overflow-y: auto;
}

/* Mobile styles */
@media (max-width: 767px) {
  .app-main {
    margin-left: 0 !important;
  }
}
</style>
