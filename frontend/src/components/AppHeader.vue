<template>
  <header v-if="showMenuButton" class="app-header">
    <Button
      icon="pi pi-bars"
      severity="secondary"
      text
      rounded
      aria-label="Toggle menu"
      :aria-expanded="menuOpen"
      @click="emit('menu-click')"
    />
    <span v-if="teams.currentTeam">{{ teams.currentTeam.name }}</span>
    <button
      v-if="projects.currentProject"
      type="button"
      aria-haspopup="dialog"
      :aria-label="`Switch project (current: ${projects.currentProject.name})`"
      @click="emit('switch-project')"
    >
      <i class="pi pi-folder" aria-hidden="true" /><span>{{ projects.currentProject.name }}</span
      ><i class="pi pi-arrow-right-arrow-left" aria-hidden="true" />
    </button>
  </header>
</template>

<script setup lang="ts">
import Button from "primevue/button"

import useProjectsStore from "../modules/projects"
import useTeamsStore from "../modules/teams"

defineProps<{
  showMenuButton: boolean
  menuOpen?: boolean
}>()
const emit = defineEmits<{
  "menu-click": []
  "switch-project": []
}>()
const teams = useTeamsStore()
const projects = useProjectsStore()
</script>

<style scoped>
.app-header,
button {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
.app-header {
  position: sticky;
  top: 0;
  z-index: 10;
  height: 4rem;
  padding: 0 0.75rem;
  border-bottom: 1px solid var(--p-content-border-color);
  background: var(--p-surface-900);
  font-size: 0.9375rem;
}
span {
  min-width: 0;
  white-space: nowrap;
  text-overflow: ellipsis;
  overflow: hidden;
}
button[aria-haspopup] {
  min-width: 0;
  max-width: 55vw;
  margin-left: auto;
  padding: 0.45rem 0.65rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  color: inherit;
  font: inherit;
  background: var(--p-content-background);
  cursor: pointer;
}
i {
  font-size: 0.8125rem;
}
</style>
