<template>
  <Drawer
    :visible="visible"
    :modal="modal"
    :dismissable="modal"
    :show-close-icon="false"
    position="left"
    class="app-sidebar"
    :pt="{ content: { class: 'app-sidebar-content' } }"
    @update:visible="emit('update:visible', $event)"
  >
    <template #header>
      <div class="sidebar-header">
        <TeamSelector @select="onTeamSelect" @create="emit('create-team')" @manage="onManageTeams" />
        <Button
          v-if="modal"
          icon="pi pi-times"
          severity="secondary"
          text
          rounded
          aria-label="Close menu"
          @click="emit('update:visible', false)"
        />
      </div>
    </template>
    <nav aria-label="Main">
      <RouterLink class="nav-item" to="/dashboard" @click="closeIfModal"><i class="pi pi-home" />Dashboard</RouterLink>
      <RouterLink class="nav-item" to="/settings/api-tokens" @click="closeIfModal"
        ><i class="pi pi-key" />API Tokens</RouterLink
      >
      <template v-if="team">
        <h2>Team</h2>
        <RouterLink v-for="item in teamLinks" :key="item.route" class="nav-item" :to="item.route" @click="closeIfModal">
          <i :class="item.icon" />{{ item.label }}
        </RouterLink>
        <h2>Project</h2>
        <section class="project-card" aria-label="Current project">
          <div v-if="projects.isLoading" class="status" role="status" aria-label="Loading projects">
            <Skeleton width="75%" height="1.25rem" /><Skeleton /><Skeleton width="85%" />
          </div>
          <div v-else-if="projects.error" class="status">
            {{ projects.error }}
            <Button label="Retry" text size="small" @click="projects.fetchProjects(team.slug)" />
          </div>
          <template v-else-if="project">
            <button
              type="button"
              class="nav-item trigger"
              aria-haspopup="dialog"
              :aria-label="`Switch project (current: ${project.name})`"
              :title="project.name"
              @click="emit('switch-project')"
            >
              <i class="pi pi-folder-open" aria-hidden="true" /><span>{{ project.name }}</span
              ><i class="pi pi-arrow-right-arrow-left switch-icon" aria-hidden="true" />
            </button>
            <div class="project-links">
              <RouterLink class="nav-item" :to="`/t/${team.slug}/p/${project.slug}/translations`" @click="closeIfModal"
                ><i class="pi pi-language" />Translation Keys</RouterLink
              >
              <RouterLink class="nav-item" :to="`/t/${team.slug}/p/${project.slug}/questions`" @click="closeIfModal"
                ><i class="pi pi-question-circle" />Questions
                <span v-if="openQuestions" class="count" :aria-label="`${openQuestions} open`">{{
                  openQuestions
                }}</span></RouterLink
              >
              <RouterLink class="nav-item" :to="`/t/${team.slug}/p/${project.slug}/glossary`" @click="closeIfModal"
                ><i class="pi pi-bookmark" />Glossary</RouterLink
              >
              <RouterLink class="nav-item" :to="`/t/${team.slug}/p/${project.slug}/settings`" @click="closeIfModal"
                ><i class="pi pi-cog" />Project Settings</RouterLink
              >
            </div>
          </template>
          <div v-else class="status">
            No projects yet
            <Button icon="pi pi-plus" label="Create project" size="small" outlined @click="emit('create-project')" />
          </div>
        </section>
      </template>
      <template v-if="authStore.isSuperadmin">
        <h2>Admin</h2>
        <RouterLink class="nav-item" to="/admin/ai-usage" @click="closeIfModal"
          ><i class="pi pi-chart-line" />AI Usage</RouterLink
        >
      </template>
    </nav>
    <footer>
      <a class="nav-item" href="https://docs.curlydots.com" target="_blank" rel="noopener"
        ><i class="pi pi-book" />Documentation</a
      >
      <UserMenu
        v-if="authStore.user"
        :user="authStore.user"
        @settings="router.push('/settings/profile')"
        @logout="onLogout"
      />
    </footer>
  </Drawer>
</template>

<script setup lang="ts">
import { useQuery } from "@tanstack/vue-query"
import Button from "primevue/button"
import Drawer from "primevue/drawer"
import Skeleton from "primevue/skeleton"
import { computed } from "vue"
import { useRoute, useRouter } from "vue-router"

import useAuthStore from "../modules/auth/stores/auth"
import useProjectsStore from "../modules/projects"
import { teamTarget } from "../modules/projects/logic/navigation"
import useTeamsStore from "../modules/teams"
import { fetchOpenQuestionCount, questionsKey } from "../modules/translations/api/questions"
import TeamSelector from "./TeamSelector.vue"
import UserMenu from "./UserMenu.vue"

const props = defineProps<{
  visible: boolean
  modal: boolean
}>()
const emit = defineEmits<{
  "update:visible": [value: boolean]
  "switch-project": []
  "create-project": []
  "create-team": []
}>()
const route = useRoute()
const router = useRouter()
const teams = useTeamsStore()
const projects = useProjectsStore()
const authStore = useAuthStore()
const team = computed(() => teams.currentTeam)
const project = computed(() => projects.currentProject)

const teamSlug = computed(() => team.value?.slug ?? "")
const projectSlug = computed(() => project.value?.slug ?? "")
const { data: openQuestions } = useQuery({
  queryKey: computed(() => [...questionsKey(teamSlug.value, projectSlug.value), "count"]),
  queryFn: () => fetchOpenQuestionCount(teamSlug.value, projectSlug.value),
  enabled: computed(() => teamSlug.value !== "" && projectSlug.value !== ""),
})

const teamLinks = computed(() => {
  const teamSlug = team.value?.slug
  const links = [
    {
      label: "Projects",
      icon: "pi pi-folder",
      route: `/t/${teamSlug}/projects`,
    },
    {
      label: "Members",
      icon: "pi pi-users",
      route: `/t/${teamSlug}/members`,
    },
    {
      label: "Usage",
      icon: "pi pi-chart-line",
      route: `/t/${teamSlug}/usage`,
    },
    {
      label: "Logs",
      icon: "pi pi-list",
      route: `/t/${teamSlug}/logs`,
    },
  ]
  if (authStore.user?.billing_enabled) {
    links.push({
      label: "Billing",
      icon: "pi pi-credit-card",
      route: `/t/${teamSlug}/billing`,
    })
  }
  links.push({
    label: "Team Settings",
    icon: "pi pi-cog",
    route: `/t/${teamSlug}/settings`,
  })
  if (authStore.isSuperadmin) {
    links.push({
      label: "Benchmarks",
      icon: "pi pi-chart-bar",
      route: `/t/${teamSlug}/benchmarks`,
    })
  }
  return links
})

const closeIfModal = () => {
  if (props.modal) {
    emit("update:visible", false)
  }
}

const onManageTeams = () => {
  closeIfModal()
  void router.push("/teams")
}

const onTeamSelect = (slug: string) => {
  emit("update:visible", false)
  const onDifferentRouteTeam = typeof route.params.teamSlug === "string" && route.params.teamSlug !== slug
  if (slug === team.value?.slug && !onDifferentRouteTeam) {
    return
  }
  const remembered = projects.lastProjectByTeam[slug]
  const rememberedSlug = typeof remembered === "string" ? remembered : undefined
  const target = teamTarget(route.name, slug, rememberedSlug)
  const usedRemembered = Boolean(rememberedSlug && "projectSlug" in target.params)
  void router.push(usedRemembered ? { ...target, state: { rememberedProject: true } } : target)
}

const onLogout = async () => {
  await authStore.logout()
  await router.push("/login")
}
</script>

<style scoped>
:global(.p-drawer-left .app-sidebar.p-drawer) {
  width: min(300px, 100vw);
  border-width: 0 1px 0 0;
}
:global(.app-sidebar .p-drawer-header) {
  box-sizing: border-box;
  height: var(--bar-height);
  padding: 0 0.75rem;
  border-bottom: 1px solid var(--p-content-border-color);
}
:global(.app-sidebar .app-sidebar-content) {
  display: flex;
  flex-direction: column;
  padding: 0.75rem;
}
.sidebar-header {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  width: 100%;
  min-width: 0;
}
nav {
  flex: 1;
  overflow-y: auto;
  padding: 0 0 0.75rem;
}
h2 {
  margin: 1rem 0.75rem 0.375rem;
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  font-weight: 400;
  text-transform: uppercase;
  color: var(--p-text-muted-color);
}
.nav-item {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.4375rem 0.75rem;
  border-radius: var(--p-content-border-radius);
  color: var(--p-text-color);
  font: inherit;
  font-size: 0.9375rem;
  font-weight: 500;
  text-decoration: none;
}
.nav-item > .pi {
  color: var(--p-text-muted-color);
  font-size: 1rem;
}
.nav-item.router-link-active > .pi {
  color: inherit;
}
.nav-item:hover {
  background: var(--p-content-hover-background);
}
.nav-item.router-link-active {
  background: var(--p-highlight-background);
  color: var(--p-highlight-color);
}
.project-card {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}
.trigger {
  width: 100%;
  cursor: pointer;
  background: var(--p-content-hover-background);
  border: 1px solid var(--p-surface-600);
  gap: 0.75rem;
}
.trigger:hover {
  background: var(--p-surface-700);
}
.trigger span {
  flex: 1;
  text-align: left;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.switch-icon {
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
}
.project-links {
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
  margin-left: 1.2rem;
  padding-left: 0.75rem;
  border-left: 1px solid var(--p-surface-600);
}
.project-links .nav-item {
  padding: 0.375rem 0.75rem;
}
.count {
  margin-inline-start: auto;
  padding: 0 0.45rem;
  border-radius: var(--p-content-border-radius);
  background: var(--p-surface-700);
  color: var(--p-text-color);
  font-family: var(--font-mono);
  font-size: 0.8125rem;
}
.status {
  display: grid;
  gap: 0.75rem;
  text-align: center;
  font-size: 0.9375rem;
  padding: 0.75rem;
  color: var(--p-text-muted-color);
}
footer {
  margin-top: auto;
  padding-top: 0.5rem;
  border-top: 1px solid var(--p-content-border-color);
}
footer :deep(.user-menu) {
  margin-top: 0.25rem;
}
</style>
