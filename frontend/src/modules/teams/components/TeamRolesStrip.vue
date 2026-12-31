<template>
  <div class="roles-strip">
    <article v-for="role in roles" :key="role.value" class="role-card">
      <div class="role-header">
        <h3>{{ role.label }}</h3>
        <span v-if="props.currentRole === role.value" class="current-role">Your role</span>
      </div>
      <p class="role-summary">{{ role.summary }}</p>
      <ul class="role-capabilities">
        <li v-for="capability in role.capabilities" :key="capability">{{ capability }}</li>
      </ul>
      <p v-if="role.note" class="role-note">{{ role.note }}</p>
    </article>
  </div>
</template>

<script setup lang="ts">
import { computed } from "vue"

import type { TeamRole } from "../logic/roles"
import { getTeamRoleDefinitions } from "../logic/roles"

interface Props {
  billingEnabled: boolean
  currentRole?: TeamRole
}

const props = defineProps<Props>()

const roles = computed(() => getTeamRoleDefinitions(props.billingEnabled))
</script>

<style scoped>
.roles-strip {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 1px;
  border-bottom: 1px solid var(--p-content-border-color);
  overflow: hidden;
}

.role-card {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
  padding: 1.5rem var(--page-gutter);
  outline: 1px solid var(--p-content-border-color);
}

.role-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.role-header h3 {
  margin: 0;
  font-size: 1rem;
  font-weight: 500;
}

.current-role {
  color: var(--p-text-muted-color);
  font-family: var(--font-mono);
  font-size: 0.8125rem;
}

.role-summary {
  margin: 0;
  font-size: 0.875rem;
  color: var(--p-text-color);
}

.role-capabilities {
  margin: 0;
  padding-left: 1.125rem;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}

.role-note {
  margin: auto 0 0;
  padding-top: 0.5rem;
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
  border-top: 1px solid var(--p-content-border-color);
}

@media (max-width: 1100px) {
  .roles-strip {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
