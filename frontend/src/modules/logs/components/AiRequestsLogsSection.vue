<template>
  <section class="log-section">
    <div class="section-bar">
      <div class="section-heading">
        <h2 id="usage-requests">AI requests</h2>
        <p class="section-desc">Every model request made for this team in the selected month.</p>
      </div>
      <div class="filters" role="group" aria-label="Filter AI requests">
        <Select v-model="month" :options="months" option-label="label" option-value="value" aria-label="Month" />
        <Select
          v-model="status"
          :options="statusOptions"
          option-label="label"
          option-value="value"
          placeholder="All statuses"
          aria-label="Status"
        />
        <Select
          v-model="project"
          :options="projectOptions"
          option-label="name"
          option-value="slug"
          :filter="projects.projects.length > 8"
          placeholder="All projects"
          aria-label="Project"
        />
        <Button
          icon="pi pi-refresh"
          severity="secondary"
          outlined
          aria-label="Refresh AI requests"
          :loading="isFetching"
          @click="refetch()"
        />
      </div>
    </div>

    <div v-if="isPending" class="page-state"><ProgressSpinner /></div>
    <div v-else-if="isError || !usage" class="page-state" role="alert">
      <p>Failed to load AI requests.</p>
      <Button label="Retry" severity="secondary" icon="pi pi-refresh" @click="refetch()" />
    </div>
    <EmptyState
      v-else-if="usage.totals.requests === 0"
      compact
      illustration="activity"
      title="No AI requests this month"
      description="Requests appear here as soon as translations run."
    />
    <EmptyState
      v-else-if="usage.records.length === 0"
      compact
      illustration="search"
      title="No matching requests"
      description="No request this month matches your filters."
    >
      <Button label="Clear filters" severity="secondary" @click="clearFilters" />
    </EmptyState>
    <template v-else>
      <UsageRecordsTable :records="usage.records" :billing-enabled="usage.billing_enabled" />
      <Paginator
        v-if="usage.last_page > 1"
        :rows="25"
        :total-records="usage.last_page * 25"
        :first="(page - 1) * 25"
        template="PrevPageLink CurrentPageReport NextPageLink"
        :current-page-report-template="`Page ${usage.page} of ${usage.last_page}`"
        @page="(event) => (page = event.page + 1)"
      />
    </template>
  </section>
</template>

<script setup lang="ts">
import { keepPreviousData, useQuery } from "@tanstack/vue-query"
import Button from "primevue/button"
import Paginator from "primevue/paginator"
import ProgressSpinner from "primevue/progressspinner"
import Select from "primevue/select"
import { computed, ref, watch } from "vue"
import { useRoute } from "vue-router"

import EmptyState from "../../../components/EmptyState.vue"
import useProjectsStore from "../../projects"
import fetchUsage from "../../usage/api/usage"
import type { UsageFilters } from "../../usage/api/usage"
import UsageRecordsTable from "../../usage/components/UsageRecordsTable.vue"
import { recentMonths } from "../../usage/logic/usage"

const props = defineProps<{
  teamSlug: string
}>()

const route = useRoute()
const projects = useProjectsStore()
const months = recentMonths(new Date(), 12)
const queryString = (value: unknown): string => (typeof value === "string" ? value : "")

const initialMonth = (): string => {
  const fromQuery = queryString(route.query.month)
  return months.some((option) => option.value === fromQuery) ? fromQuery : months[0].value
}

const month = ref(initialMonth())
const status = ref(queryString(route.query.status))
const project = ref(queryString(route.query.project))
const page = ref(1)

const statusOptions = [
  { label: "All statuses", value: "" },
  { label: "Succeeded", value: "succeeded" },
  { label: "Failed", value: "failed" },
]
const projectOptions = computed(() => [{ name: "All projects", slug: "" }, ...projects.projects])

const filters = computed((): UsageFilters => ({
  status: status.value || undefined,
  project: project.value || undefined,
}))

const clearFilters = (): void => {
  status.value = ""
  project.value = ""
}

watch(
  () => props.teamSlug,
  () => {
    clearFilters()
    page.value = 1
  },
)

watch(
  () => [route.query.month, route.query.status, route.query.project],
  () => {
    const nextMonth = queryString(route.query.month)
    if (nextMonth && months.some((option) => option.value === nextMonth)) {
      month.value = nextMonth
    }
    if (route.query.status !== undefined) {
      status.value = queryString(route.query.status)
    }
    if (route.query.project !== undefined) {
      project.value = queryString(route.query.project)
    }
  },
)

watch([month, () => props.teamSlug, filters], () => {
  page.value = 1
})

const {
  data: usage,
  isPending,
  isFetching,
  isError,
  refetch,
} = useQuery({
  queryKey: computed(() => ["usage", props.teamSlug, month.value, page.value, filters.value]),
  queryFn: () => fetchUsage(props.teamSlug, { month: month.value, page: page.value, ...filters.value }),
  placeholderData: keepPreviousData,
})
</script>

<style scoped>
.log-section {
  display: flex;
  flex-direction: column;
}
.section-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 1rem;
  padding: 1.5rem var(--page-gutter) 1rem;
  border-bottom: 1px solid var(--p-content-border-color);
}
.section-heading {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}
.section-heading h2 {
  margin: 0;
  font-size: 1.125rem;
}
.section-desc {
  margin: 0;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.625rem;
}
.filters :deep(.p-select) {
  min-width: 10rem;
}
</style>
