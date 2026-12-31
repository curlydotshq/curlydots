<template>
  <div class="app-page">
    <header class="page-bar">
      <div class="heading">
        <template v-if="scope">
          <span class="scope">{{ scope }}</span>
          <span class="slash" aria-hidden="true">/</span>
        </template>
        <h1>{{ title }}</h1>
      </div>
      <div v-if="$slots.actions" class="actions"><slot name="actions" /></div>
    </header>
    <TeamStatusBanner />
    <p v-if="description" class="description">{{ description }}</p>
    <slot />
  </div>
</template>

<script setup lang="ts">
import { computed } from "vue"
import { useRoute } from "vue-router"

import TeamStatusBanner from "../modules/billing/components/TeamStatusBanner.vue"
import useProjectsStore from "../modules/projects"
import useTeamsStore from "../modules/teams"

defineProps<{
  title: string
  description?: string
}>()

const route = useRoute()
const teams = useTeamsStore()
const projects = useProjectsStore()
const scope = computed(() => {
  const matchesTeam = typeof route.params.teamSlug === "string" && route.params.teamSlug === teams.currentTeamSlug
  if (!matchesTeam) {
    return undefined
  }
  if (route.params.projectSlug && route.params.projectSlug === projects.currentProjectSlug) {
    return projects.currentProject?.name
  }
  return teams.currentTeam?.name
})
</script>

<style scoped>
.page-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.75rem 1rem;
  min-height: var(--bar-height);
  box-sizing: border-box;
  padding: 0.5rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
  justify-content: space-between;
  background: var(--p-surface-900);
}
.heading {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 0 0.625rem;
  min-width: 0;
  font-size: 1.125rem;
  overflow-wrap: anywhere;
}
h1 {
  margin: 0;
  font-size: inherit;
  font-weight: 500;
}
.scope {
  color: var(--p-text-muted-color);
}
.slash {
  color: var(--p-surface-500);
}
.actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.75rem;
}
.description {
  margin: 0;
  padding: 1.25rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
  color: var(--p-text-muted-color);
}
</style>
