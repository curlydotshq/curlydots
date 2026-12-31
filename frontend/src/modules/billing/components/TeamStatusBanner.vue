<template>
  <div v-if="alert" class="team-status-banner" :class="alert.severity" role="region" aria-label="Team status">
    <i class="pi" :class="alert.icon" aria-hidden="true" />
    <span class="message">{{ alert.message }}</span>
    <div v-if="alert.actions.length" class="actions">
      <RouterLink v-for="action in alert.actions" :key="action.to.name" :to="action.to">
        {{ action.label }} →
      </RouterLink>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from "vue"
import { useRoute } from "vue-router"

import useAuthStore from "../../auth/stores/auth"
import useTeamsStore from "../../teams"
import { resolveGlobalAlert, shouldFetchTeamBillingStatus } from "../logic/globalAlert"
import { useTeamBillingStatus } from "../logic/useTeamBillingStatus"

const route = useRoute()
const authStore = useAuthStore()
const teamsStore = useTeamsStore()

const teamSlug = computed(() => (typeof route.params.teamSlug === "string" ? route.params.teamSlug : undefined))
const enabled = computed(() =>
  shouldFetchTeamBillingStatus({
    billingEnabled: authStore.user?.billing_enabled,
    routeName: route.name,
    teamSlug: teamSlug.value,
    currentTeamSlug: teamsStore.currentTeamSlug,
  }),
)

const { data: billing } = useTeamBillingStatus(teamSlug, enabled)

const alert = computed(() => {
  if (!enabled.value) {
    return null
  }
  return resolveGlobalAlert({
    billing: billing.value,
    teamSlug: teamSlug.value,
    routeName: route.name,
    section: route.query.section,
  })
})
</script>

<style scoped>
.team-status-banner {
  flex: none;
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 0.375rem 0.75rem;
  padding: 0.6875rem var(--page-gutter);
  border-bottom: 1px solid transparent;
  font-size: 0.9375rem;
  line-height: 1.45;
}

.team-status-banner.warn {
  color: var(--attention);
  background: color-mix(in srgb, var(--p-orange-500) 9%, var(--p-surface-950));
  border-bottom-color: color-mix(in srgb, var(--p-orange-500) 35%, var(--p-surface-950));
}

.team-status-banner.error {
  color: var(--danger);
  background: color-mix(in srgb, var(--p-red-500) 9%, var(--p-surface-950));
  border-bottom-color: color-mix(in srgb, var(--p-red-500) 35%, var(--p-surface-950));
}

.team-status-banner > .pi {
  font-size: 1rem;
}

.message {
  min-width: 0;
}

.actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem 1rem;
}

.actions a {
  font-weight: 500;
  white-space: nowrap;
  text-decoration: underline;
  text-underline-offset: 0.25em;
}

.actions a:focus-visible {
  outline: 2px solid currentColor;
  outline-offset: 2px;
  border-radius: 2px;
}

@media (max-width: 640px) {
  .team-status-banner {
    grid-template-columns: auto minmax(0, 1fr);
    align-items: start;
  }

  .team-status-banner > .pi {
    margin-top: 0.2rem;
  }

  .actions {
    grid-column: 2;
  }
}
</style>
