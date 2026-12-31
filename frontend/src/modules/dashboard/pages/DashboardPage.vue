<template>
  <AppPage title="Dashboard">
    <template #actions>
      <p v-if="projects.length" class="summary" aria-live="polite">{{ summary(projects) }}</p>
    </template>

    <EmailConfirmationResult :waiting-team-slugs="waitingTeamSlugs" />

    <div v-if="isPending" class="page-state"><ProgressSpinner /></div>
    <div v-else-if="isError && !dashboardData" class="page-state" role="alert">
      <p>Failed to load dashboard data.</p>
      <Button label="Retry" severity="secondary" icon="pi pi-refresh" :loading="dashboardQuery.isFetching.value" @click="refetch()" />
    </div>
    <template v-else-if="dashboardData">
      <section v-if="setupProjects.length" class="setup page-section">
        <h2><i class="pi pi-exclamation-triangle" aria-hidden="true" /> Setup required</h2>
        <div v-for="project in setupProjects" :key="project.project_id" class="setup-row">
          <div>
            <strong>{{ project.project_name }}</strong> · {{ project.team_name }}
            <ul>
              <li v-for="issue in project.needs_setup_issues" :key="issue">
                {{ issueLabelMap[issue] ?? "Check project settings" }}
              </li>
            </ul>
          </div>
          <Button
            as="router-link"
            :to="projectRoute(project, 'settings')"
            label="Open settings"
            severity="secondary"
          />
        </div>
      </section>

      <DashboardUsageCard
        v-if="teamsStore.currentTeam"
        :team-slug="teamsStore.currentTeam.slug"
        :team-name="teamsStore.currentTeam.name"
      />

      <section>
        <div class="section-bar">
          <h2>Projects</h2>
          <span class="count">{{ projects.length }}</span>
        </div>
        <div v-if="projects.length" class="projects">
          <DashboardProjectCard v-for="project in projects" :key="project.project_id" :project="project" />
        </div>
        <EmptyState v-else illustration="projects" title="No projects yet">
          <template #details><StarterCreditSteps :team-slug="teamsStore.effectiveTeamSlug" /></template>
          <Button
            v-if="teamsStore.effectiveTeamSlug"
            as="router-link"
            :to="{ name: 'team-projects', params: { teamSlug: teamsStore.effectiveTeamSlug } }"
            label="Open projects"
          />
          <Button v-else label="Create team" icon="pi pi-plus" @click="showCreateTeamModal = true" />
        </EmptyState>
      </section>

      <section>
        <div class="section-bar">
          <h2>14-day activity</h2>
          <p>New translation values per day</p>
        </div>
        <div class="activity">
          <DailyChart
            v-if="hasActivity"
            label="New translation values per day and project in the last 14 days"
            :days="dashboardData?.chart.days ?? []"
            :series="styledSeries"
            :left="{ format: (value) => value.toLocaleString() }"
          />
          <EmptyState v-else compact illustration="activity" title="No translation activity in the last 14 days." />
        </div>
      </section>
    </template>

    <CreateTeamModal v-model:visible="showCreateTeamModal" @created="openTeam" />
  </AppPage>
</template>

<script setup lang="ts">
import AppPage from "../../../components/AppPage.vue"
import DailyChart from "../../../components/DailyChart.vue"
import EmptyState from "../../../components/EmptyState.vue"
import type { ChartSeries } from "../../../logic/dailyChart"
import { useQuery } from "@tanstack/vue-query"
import Button from "primevue/button"
import ProgressSpinner from "primevue/progressspinner"
import { computed, ref } from "vue"
import { useRouter } from "vue-router"
import EmailConfirmationResult from "../../billing/components/EmailConfirmationResult.vue"
import StarterCreditSteps from "../../billing/components/StarterCreditSteps.vue"
import useTeamsStore from "../../teams"
import CreateTeamModal from "../../teams/components/CreateTeamModal.vue"
import DashboardUsageCard from "../../usage/components/DashboardUsageCard.vue"
import fetchDashboard from "../api/dashboard"
import DashboardProjectCard from "../components/DashboardProjectCard.vue"
import { pollInterval, projectRoute, summary } from "../logic/status"
import type { DashboardProjectSeries } from "../types"

const issueLabelMap: Record<string, string> = {
  incomplete_settings: "Incomplete settings",
  missing_translation_rules: "Missing global translation rules",
  missing_translation_context: "Missing translation context",
  no_target_languages: "No target languages configured",
}

const router = useRouter()
const teamsStore = useTeamsStore()
const showCreateTeamModal = ref(false)
const openTeam = (teamSlug: string) => router.push({ name: "team-projects", params: { teamSlug } })
const dashboardQuery = useQuery({
  queryKey: ["dashboard"],
  queryFn: fetchDashboard,
  retry: 2,
  refetchInterval: (query) => pollInterval(query.state.data?.projects ?? []),
})

const { data: dashboardData, isPending, isError, refetch } = dashboardQuery
const projects = computed(() => dashboardData.value?.projects ?? [])
const waitingTeamSlugs = computed(() => projects.value.filter((project) => project.missing_translations > 0).map((project) => project.team_slug))
const setupProjects = computed(() => projects.value.filter((project) => project.needs_setup_issues.length > 0))
const hasActivity = computed(() => chartSeries.value.some((series) => series.data.some((value) => value > 0)))

const chartSeries = computed<{ name: string; data: number[] }[]>(() => {
  if (!dashboardData.value) {
    return []
  }

  return dashboardData.value.chart.series.map((series: DashboardProjectSeries) => ({
    name: series.project_name,
    data: series.values,
  }))
})

// Projects differ by shade and dash instead of hue, and the busiest ones get the most visible lines.
const lineStyles = [
  { color: "#ffffff", dash: 0 },
  { color: "#8a8a8a", dash: 0 },
  { color: "#ffffff", dash: 5 },
  { color: "#8a8a8a", dash: 5 },
  { color: "#d4d4d4", dash: 2 },
  { color: "#6e6e6e", dash: 2 },
]
const styledSeries = computed<ChartSeries[]>(() => {
  const totals = chartSeries.value.map((series) => series.data.reduce((sum, value) => sum + value, 0))
  const ranking = totals.map((_total, index) => index).sort((first, second) => totals[second] - totals[first])
  return chartSeries.value.map(({ name, data }, index) => {
    const { color, dash } = lineStyles[ranking.indexOf(index) % lineStyles.length]
    return { name, data, color, dash, type: "line", format: (value) => (value ?? 0).toLocaleString() }
  })
})
</script>

<style scoped>
.summary {
  margin: 0;
  color: var(--p-text-muted-color);
}
.projects {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1px;
  border-bottom: 1px solid var(--p-content-border-color);
  background: var(--p-content-border-color);
}
.projects > :last-child:nth-child(odd) {
  grid-column: 1 / -1;
}
.setup {
  overflow-wrap: anywhere;
}
.setup h2 {
  color: var(--attention);
}
.setup h2 i {
  margin-right: 0.35rem;
}
.setup-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 1rem;
  margin-top: 1.25rem;
}
.setup-row + .setup-row {
  border-top: 1px solid var(--p-content-border-color);
  padding-top: 1.25rem;
}
.setup strong {
  font-weight: 500;
}
ul {
  margin: 0.4rem 0 0;
  padding-left: 1.1rem;
  color: var(--p-text-muted-color);
}
.activity {
  padding: 1.5rem calc(var(--page-gutter) - 0.75rem);
}
@media (max-width: 1080px) {
  .projects {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
