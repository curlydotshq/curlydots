<template>
  <section class="log-section">
    <div class="section-bar">
      <div class="section-heading">
        <h2 id="sync-run-logs">Sync &amp; PR runs</h2>
        <p class="section-desc">
          Translation sync runs triggered by webhooks or the CLI, including translation progress, pull request links,
          and errors.
        </p>
      </div>
      <div class="filters" role="group" aria-label="Filter sync runs">
        <Select
          v-model="project"
          :options="projectOptions"
          option-label="name"
          option-value="slug"
          :filter="projects.projects.length > 8"
          placeholder="All projects"
          aria-label="Project"
        />
        <Select
          v-model="status"
          :options="statusOptions"
          option-label="label"
          option-value="value"
          placeholder="All statuses"
          aria-label="Run status"
        />
        <Select
          v-model="pullRequestStatus"
          :options="pullRequestStatusOptions"
          option-label="label"
          option-value="value"
          placeholder="All PR states"
          aria-label="PR status"
        />
        <Button
          icon="pi pi-refresh"
          severity="secondary"
          outlined
          aria-label="Refresh sync runs"
          :loading="isFetching"
          @click="refetch()"
        />
      </div>
    </div>

    <div v-if="isPending" class="page-state"><ProgressSpinner /></div>
    <div v-else-if="isError || !data" class="page-state" role="alert">
      <p>Failed to load sync runs.</p>
      <Button label="Retry" severity="secondary" icon="pi pi-refresh" @click="refetch()" />
    </div>
    <EmptyState
      v-else-if="data.records.length === 0 && hasFilters"
      compact
      illustration="search"
      title="No matching sync runs"
      description="No translation sync run matches your current filters."
    >
      <Button label="Clear filters" severity="secondary" @click="clearFilters" />
    </EmptyState>
    <EmptyState
      v-else-if="data.records.length === 0"
      compact
      illustration="activity"
      title="No sync runs yet"
      description="Runs appear here once the CLI or a GitHub webhook syncs translations."
    />
    <template v-else>
      <div class="table-wrap" role="region" aria-labelledby="sync-run-logs" tabindex="0">
        <table>
          <thead>
            <tr>
              <th scope="col">Time (UTC)</th>
              <th scope="col">Project · repository</th>
              <th scope="col">Trigger</th>
              <th scope="col">Status</th>
              <th scope="col">Keys</th>
              <th scope="col">Pull request</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="record in data.records" :key="record.id">
              <tr :class="{ 'has-error': record.failure_reason }">
                <td class="time mono">{{ formatTimestamp(record.created_at) }}</td>
                <td class="project">
                  <span>{{ record.project_name ?? "–" }}</span>
                  <small v-if="record.github_repository" class="mono">
                    {{ record.github_repository
                    }}<template v-if="record.github_base_branch"> · {{ record.github_base_branch }}</template>
                  </small>
                </td>
                <td class="mono">
                  <span>{{ record.trigger === "webhook" ? "Webhook" : "CLI" }}</span>
                  <small v-if="record.delivery_id" :title="record.delivery_id">{{ shortId(record.delivery_id) }}</small>
                </td>
                <td class="mono">
                  <span class="status-badge" :class="runStatusClass(record.status)">
                    {{ runStatusLabel(record.status) }}
                  </span>
                  <small v-if="record.status === 'processing' && record.pending_batch_jobs > 0">
                    {{ record.pending_batch_jobs }} batch{{ record.pending_batch_jobs === 1 ? "" : "es" }} left
                  </small>
                </td>
                <td class="mono">
                  <span>{{ record.changed_keys_count }} changed</span>
                  <small>{{ record.imported_keys_count }} imported</small>
                </td>
                <td class="mono">
                  <a
                    v-if="record.pull_request_url"
                    :href="record.pull_request_url"
                    target="_blank"
                    rel="noopener noreferrer"
                  >
                    Open PR →
                  </a>
                  <span v-else class="status-badge" :class="prStatusClass(record.pull_request_status)">
                    {{ prStatusLabel(record.pull_request_status) }}
                  </span>
                </td>
              </tr>
              <tr v-if="record.failure_reason">
                <td colspan="6" class="details error-msg">{{ record.failure_reason }}</td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
      <Paginator
        v-if="data.last_page > 1"
        :rows="25"
        :total-records="data.total"
        :first="(page - 1) * 25"
        template="PrevPageLink CurrentPageReport NextPageLink"
        :current-page-report-template="`Page ${data.page} of ${data.last_page}`"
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
import { fetchTranslationSyncRunLogs } from "../api/logs"
import type { TranslationSyncRunLogFilters } from "../api/logs"

const props = defineProps<{
  teamSlug: string
}>()

const route = useRoute()
const projects = useProjectsStore()
const queryString = (value: unknown): string => (typeof value === "string" ? value : "")

const project = ref(queryString(route.query.project))
const status = ref(queryString(route.query.status))
const pullRequestStatus = ref(queryString(route.query.pull_request_status))
const page = ref(1)

const projectOptions = computed(() => [{ name: "All projects", slug: "" }, ...projects.projects])
const statusOptions = [
  { label: "All statuses", value: "" },
  { label: "Processing", value: "processing" },
  { label: "Completed", value: "completed" },
  { label: "Failed", value: "failed" },
]
const pullRequestStatusOptions = [
  { label: "All PR states", value: "" },
  { label: "Pending", value: "pending" },
  { label: "Created", value: "created" },
  { label: "No changes", value: "noop" },
  { label: "Failed", value: "failed" },
  { label: "Not applicable", value: "not_applicable" },
]

const filters = computed((): TranslationSyncRunLogFilters => ({
  project: project.value || undefined,
  status: status.value || undefined,
  pull_request_status: pullRequestStatus.value || undefined,
}))

const hasFilters = computed(
  (): boolean => project.value !== "" || status.value !== "" || pullRequestStatus.value !== "",
)

const clearFilters = (): void => {
  project.value = ""
  status.value = ""
  pullRequestStatus.value = ""
}

watch(
  () => props.teamSlug,
  () => {
    clearFilters()
    page.value = 1
  },
)

watch(
  () => [route.query.project, route.query.status, route.query.pull_request_status],
  () => {
    if (route.query.project !== undefined) {
      project.value = queryString(route.query.project)
    }
    if (route.query.status !== undefined) {
      status.value = queryString(route.query.status)
    }
    if (route.query.pull_request_status !== undefined) {
      pullRequestStatus.value = queryString(route.query.pull_request_status)
    }
  },
)

watch([() => props.teamSlug, filters], () => {
  page.value = 1
})

const { data, isPending, isFetching, isError, refetch } = useQuery({
  queryKey: computed(() => ["logs", "translation-sync-runs", props.teamSlug, page.value, filters.value]),
  queryFn: () => fetchTranslationSyncRunLogs(props.teamSlug, { page: page.value, ...filters.value }),
  placeholderData: keepPreviousData,
})

const timestampFormatter = new Intl.DateTimeFormat("en-US", {
  dateStyle: "short",
  timeStyle: "short",
  timeZone: "UTC",
})
const formatTimestamp = (iso: string): string => timestampFormatter.format(new Date(iso))
const shortId = (id: string): string => (id.length > 14 ? `${id.slice(0, 12)}…` : id)

const runStatusLabel = (value: string): string =>
  ({ processing: "Processing", completed: "Completed", failed: "Failed" })[value] ?? value

const runStatusClass = (value: string): string => ({ processing: "warn", completed: "ok", failed: "fail" })[value] ?? ""

const prStatusLabel = (value: string): string =>
  ({
    pending: "Pending",
    created: "Created",
    noop: "No file changes",
    failed: "Failed",
    not_applicable: "–",
  })[value] ?? value

const prStatusClass = (value: string): string =>
  ({ pending: "warn", created: "ok", noop: "muted-badge", failed: "fail", not_applicable: "muted-badge" })[value] ?? ""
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
  min-width: 9.5rem;
}
.table-wrap {
  overflow-x: auto;
}
table {
  width: 100%;
  border-collapse: collapse;
}
th,
td {
  padding: 0.875rem 1rem;
  border-bottom: 1px solid var(--p-content-border-color);
  text-align: left;
  vertical-align: top;
}
th {
  color: var(--p-text-muted-color);
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  font-weight: 400;
  white-space: nowrap;
}
th:first-child,
td:first-child {
  padding-left: var(--page-gutter);
}
th:last-child,
td:last-child {
  padding-right: var(--page-gutter);
}
.mono {
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  white-space: nowrap;
}
.time {
  color: var(--p-text-muted-color);
}
.project {
  min-width: 12rem;
}
.project span,
td small {
  display: block;
}
td small {
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
  margin-top: 0.15rem;
}
.has-error td {
  padding-bottom: 0.25rem;
  border-bottom: 0;
}
.details {
  padding-top: 0.25rem;
  font-size: 0.875rem;
  line-height: 1.45;
  overflow-wrap: anywhere;
}
.error-msg {
  color: var(--danger);
}
.status-badge {
  display: inline-block;
  font-weight: 500;
}
.status-badge.ok {
  color: var(--p-green-400, #4ade80);
}
.status-badge.warn {
  color: var(--attention);
}
.status-badge.fail {
  color: var(--danger);
}
.status-badge.muted-badge {
  color: var(--p-text-muted-color);
}
</style>
