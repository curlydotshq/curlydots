<template>
  <AppPage title="Usage">
    <template #actions>
      <Select v-model="month" :options="months" option-label="label" option-value="value" aria-label="Month" />
      <RouterLink
        class="logs-link-btn"
        :to="{ name: 'team-logs', params: { teamSlug, section: 'ai-requests' }, query: { month } }"
      >
        <i class="pi pi-list" aria-hidden="true" />
        View request logs
      </RouterLink>
    </template>

    <div v-if="isPending" class="page-state"><ProgressSpinner /></div>
    <div v-else-if="isError || !usage" class="page-state" role="alert">
      <p>Failed to load usage.</p>
      <Button label="Retry" severity="secondary" icon="pi pi-refresh" @click="refetch()" />
    </div>
    <template v-else>
      <UsageTotals
        :totals="usage.totals"
        :billing-enabled="usage.billing_enabled"
        :balance-micros="billing?.credit_balance_usd_micros"
      />

      <EmptyState
        v-if="usage.totals.requests === 0"
        compact
        illustration="activity"
        title="No AI requests this month"
        description="Usage summaries and charts appear here as soon as translations run."
      >
        <RouterLink
          class="logs-inline-link"
          :to="{ name: 'team-logs', params: { teamSlug, section: 'github-webhooks' } }"
        >
          Inspect GitHub webhook &amp; sync logs →
        </RouterLink>
      </EmptyState>
      <template v-else>
        <section v-if="usage.daily.length > 0">
          <div class="section-bar">
            <div>
              <h2>Daily usage</h2>
              <p class="section-subtitle">
                <template v-if="usage.billing_enabled">
                  Daily AI credit used (bars) and total requests (line) in UTC.
                </template>
                <template v-else> Daily succeeded and failed AI requests in UTC. </template>
              </p>
            </div>
            <div class="section-links">
              <RouterLink
                v-if="usage.totals.failed_requests > 0"
                class="logs-inline-link danger-link"
                :to="{
                  name: 'team-logs',
                  params: { teamSlug, section: 'ai-requests' },
                  query: { month, status: 'failed' },
                }"
              >
                View {{ usage.totals.failed_requests.toLocaleString("en-US") }} failed requests →
              </RouterLink>
              <RouterLink
                class="logs-inline-link"
                :to="{ name: 'team-logs', params: { teamSlug, section: 'ai-requests' }, query: { month } }"
              >
                All AI requests →
              </RouterLink>
            </div>
          </div>
          <div class="chart">
            <UsageDailyChart :daily="usage.daily" :billing-enabled="usage.billing_enabled" />
          </div>
        </section>

        <section v-if="usage.projects.length > 0">
          <div class="section-bar">
            <div>
              <h2>Projects</h2>
              <p class="section-subtitle">Click a project to open its filtered AI request logs.</p>
            </div>
          </div>
          <UsageBreakdownTable
            :rows="usage.projects"
            row-key="project_id"
            label-header="Project"
            :label="projectLabel"
            :billing-enabled="usage.billing_enabled"
            show-failed
            show-own-key
          >
            <template #label="{ row }">
              <RouterLink
                v-if="row.project_slug"
                class="project-log-link"
                :to="{
                  name: 'team-logs',
                  params: { teamSlug, section: 'ai-requests' },
                  query: { month, project: row.project_slug },
                }"
              >
                {{ row.project_name ?? row.project_slug }}
              </RouterLink>
              <span v-else>{{ projectLabel(row) }}</span>
            </template>
          </UsageBreakdownTable>
        </section>

        <section v-if="usage.models.length > 0">
          <div class="section-bar">
            <div>
              <h2>Models on your API key</h2>
              <p class="section-subtitle">Requests that ran on your own API key, by provider and model.</p>
            </div>
          </div>
          <UsageBreakdownTable
            :rows="usage.models"
            row-key="model"
            label-header="Provider / model"
            :label="modelLabel"
            :billing-enabled="false"
          />
        </section>
      </template>
    </template>
  </AppPage>
</template>

<script setup lang="ts">
import { keepPreviousData, useQuery } from "@tanstack/vue-query"
import Button from "primevue/button"
import ProgressSpinner from "primevue/progressspinner"
import Select from "primevue/select"
import { computed, ref } from "vue"
import { useRoute } from "vue-router"

import AppPage from "../../../components/AppPage.vue"
import EmptyState from "../../../components/EmptyState.vue"
import type { TeamAiUsageModelData, TeamAiUsageProjectData } from "../../../types/generated"
import { useTeamBillingStatus } from "../../billing/logic/useTeamBillingStatus"
import fetchUsage from "../api/usage"
import UsageBreakdownTable from "../components/UsageBreakdownTable.vue"
import UsageDailyChart from "../components/UsageDailyChart.vue"
import UsageTotals from "../components/UsageTotals.vue"
import { recentMonths } from "../logic/usage"

const route = useRoute()
const teamSlug = computed(() => String(route.params.teamSlug))

const months = recentMonths(new Date(), 12)
const month = ref(months[0].value)

const {
  data: usage,
  isPending,
  isError,
  refetch,
} = useQuery({
  queryKey: computed(() => ["usage", teamSlug.value, month.value]),
  queryFn: () => fetchUsage(teamSlug.value, { month: month.value }),
  placeholderData: keepPreviousData,
})
const { data: billing } = useTeamBillingStatus(
  teamSlug,
  computed(() => usage.value?.billing_enabled === true),
)

const projectLabel = (row: TeamAiUsageProjectData): string => row.project_name ?? "No project"
const modelLabel = (row: TeamAiUsageModelData): string => `${row.provider} / ${row.model}`
</script>

<style scoped>
.logs-link-btn {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.5rem 0.875rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  color: var(--p-text-color);
  font-size: 0.875rem;
  font-weight: 500;
  text-decoration: none;
  white-space: nowrap;
}
.logs-link-btn:hover {
  background: var(--p-content-hover-background);
}
.section-subtitle {
  margin: 0.25rem 0 0;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.section-links {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 1rem;
}
.logs-inline-link {
  color: var(--p-primary-color);
  font-size: 0.875rem;
  font-weight: 500;
  text-decoration: none;
  white-space: nowrap;
}
.logs-inline-link:hover {
  text-decoration: underline;
}
.danger-link {
  color: var(--danger);
}
.project-log-link {
  color: inherit;
  text-decoration: none;
}
.project-log-link:hover {
  color: var(--p-primary-color);
  text-decoration: underline;
}
.chart {
  padding: 1.5rem calc(var(--page-gutter) - 0.75rem);
  border-bottom: 1px solid var(--p-content-border-color);
}
</style>
