<template>
  <section class="log-section">
    <div class="section-bar">
      <div class="section-heading">
        <h2 id="github-webhook-logs">GitHub webhooks</h2>
        <p class="section-desc">
          Incoming webhook receipts matched to your team's repositories, signature verification outcomes, and CLI
          checkout sync status.
        </p>
      </div>
      <div class="filters" role="group" aria-label="Filter GitHub webhooks">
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
          v-model="receiptStatus"
          :options="receiptStatusOptions"
          option-label="label"
          option-value="value"
          placeholder="All receipts"
          aria-label="Receipt status"
        />
        <Select
          v-model="cliSyncStatus"
          :options="cliSyncStatusOptions"
          option-label="label"
          option-value="value"
          placeholder="All sync states"
          aria-label="CLI sync status"
        />
        <Select
          v-model="event"
          :options="eventOptions"
          option-label="label"
          option-value="value"
          placeholder="All events"
          aria-label="Event"
        />
        <Button
          icon="pi pi-refresh"
          severity="secondary"
          outlined
          aria-label="Refresh GitHub webhooks"
          :loading="isFetching"
          @click="refetch()"
        />
      </div>
    </div>

    <div v-if="isPending" class="page-state"><ProgressSpinner /></div>
    <div v-else-if="isError || !data" class="page-state" role="alert">
      <p>Failed to load GitHub webhook logs.</p>
      <Button label="Retry" severity="secondary" icon="pi pi-refresh" @click="refetch()" />
    </div>
    <EmptyState
      v-else-if="data.records.length === 0 && hasFilters"
      compact
      illustration="search"
      title="No matching webhook deliveries"
      description="No GitHub webhook delivery matches your current filters."
    >
      <Button label="Clear filters" severity="secondary" @click="clearFilters" />
    </EmptyState>
    <EmptyState
      v-else-if="data.records.length === 0"
      compact
      illustration="activity"
      title="No GitHub webhooks received yet"
      description="Webhook deliveries appear here as soon as GitHub sends a push or ping event to /api/github/webhooks."
    />
    <template v-else>
      <div class="table-wrap" role="region" aria-labelledby="github-webhook-logs" tabindex="0">
        <table>
          <thead>
            <tr>
              <th scope="col">Time (UTC)</th>
              <th scope="col">Project · repository</th>
              <th scope="col">Event · delivery</th>
              <th scope="col">Receipt</th>
              <th scope="col">CLI sync</th>
              <th scope="col">Details</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="record in data.records" :key="record.id">
              <td class="time mono">{{ formatTimestamp(record.received_at) }}</td>
              <td class="project">
                <span>{{ record.project_name ?? "–" }}</span>
                <small class="mono">
                  {{ record.repository }}<template v-if="record.branch"> · {{ record.branch }}</template
                  ><template v-if="record.commit_sha"> · {{ record.commit_sha.slice(0, 7) }}</template>
                </small>
              </td>
              <td class="mono">
                <span>{{ record.event }}</span>
                <small v-if="record.delivery_id" :title="record.delivery_id">{{ shortId(record.delivery_id) }}</small>
              </td>
              <td class="mono">
                <span class="status-badge" :class="receiptClass(record.receipt_status)">
                  {{ receiptLabel(record.receipt_status) }}
                </span>
                <small>HTTP {{ record.http_status }}</small>
              </td>
              <td class="mono">
                <span v-if="record.cli_sync_status" class="status-badge" :class="syncClass(record.cli_sync_status)">
                  {{ syncLabel(record.cli_sync_status) }}
                </span>
                <span v-else class="muted">–</span>
                <small v-if="record.pull_request_url">
                  <a :href="record.pull_request_url" target="_blank" rel="noopener noreferrer">Open PR →</a>
                </small>
                <small v-else-if="record.sync_run_status">Run: {{ record.sync_run_status }}</small>
              </td>
              <td class="details">
                <span
                  v-if="record.message"
                  :class="{ 'error-msg': record.receipt_status === 'rejected' || record.cli_sync_status === 'failed' }"
                >
                  {{ record.message }}
                </span>
                <span v-else-if="record.cli_sync_status === 'queued'" class="muted"
                  >Waiting for the sync to start.</span
                >
                <span v-else class="muted">–</span>
              </td>
            </tr>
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
import { fetchGithubWebhookLogs } from "../api/logs"
import type { GithubWebhookLogFilters } from "../api/logs"

const props = defineProps<{
  teamSlug: string
}>()

const route = useRoute()
const projects = useProjectsStore()
const queryString = (value: unknown): string => (typeof value === "string" ? value : "")

const project = ref(queryString(route.query.project))
const receiptStatus = ref(queryString(route.query.receipt_status))
const cliSyncStatus = ref(queryString(route.query.cli_sync_status))
const event = ref(queryString(route.query.event))
const page = ref(1)

const projectOptions = computed(() => [{ name: "All projects", slug: "" }, ...projects.projects])
const receiptStatusOptions = [
  { label: "All receipts", value: "" },
  { label: "Accepted", value: "accepted" },
  { label: "Ignored", value: "ignored" },
  { label: "Rejected", value: "rejected" },
]
const cliSyncStatusOptions = [
  { label: "All sync states", value: "" },
  { label: "Queued", value: "queued" },
  { label: "Running", value: "running" },
  { label: "Completed", value: "completed" },
  { label: "Failed", value: "failed" },
]
const eventOptions = [
  { label: "All events", value: "" },
  { label: "push", value: "push" },
  { label: "ping", value: "ping" },
]

const filters = computed((): GithubWebhookLogFilters => ({
  project: project.value || undefined,
  receipt_status: receiptStatus.value || undefined,
  cli_sync_status: cliSyncStatus.value || undefined,
  event: event.value || undefined,
}))

const hasFilters = computed(
  (): boolean => project.value !== "" || receiptStatus.value !== "" || cliSyncStatus.value !== "" || event.value !== "",
)

const clearFilters = (): void => {
  project.value = ""
  receiptStatus.value = ""
  cliSyncStatus.value = ""
  event.value = ""
}

watch(
  () => props.teamSlug,
  () => {
    clearFilters()
    page.value = 1
  },
)

watch(
  () => [route.query.project, route.query.receipt_status, route.query.cli_sync_status, route.query.event],
  () => {
    if (route.query.project !== undefined) {
      project.value = queryString(route.query.project)
    }
    if (route.query.receipt_status !== undefined) {
      receiptStatus.value = queryString(route.query.receipt_status)
    }
    if (route.query.cli_sync_status !== undefined) {
      cliSyncStatus.value = queryString(route.query.cli_sync_status)
    }
    if (route.query.event !== undefined) {
      event.value = queryString(route.query.event)
    }
  },
)

watch([() => props.teamSlug, filters], () => {
  page.value = 1
})

const { data, isPending, isFetching, isError, refetch } = useQuery({
  queryKey: computed(() => ["logs", "github-webhooks", props.teamSlug, page.value, filters.value]),
  queryFn: () => fetchGithubWebhookLogs(props.teamSlug, { page: page.value, ...filters.value }),
  placeholderData: keepPreviousData,
})

const timestampFormatter = new Intl.DateTimeFormat("en-US", {
  dateStyle: "short",
  timeStyle: "short",
  timeZone: "UTC",
})
const formatTimestamp = (iso: string): string => timestampFormatter.format(new Date(iso))
const shortId = (id: string): string => (id.length > 14 ? `${id.slice(0, 12)}…` : id)

const receiptLabel = (status: string): string =>
  ({ accepted: "Accepted", ignored: "Ignored", rejected: "Rejected" })[status] ?? status

const receiptClass = (status: string): string =>
  ({ accepted: "ok", ignored: "muted-badge", rejected: "fail" })[status] ?? ""

const syncLabel = (status: string): string =>
  ({ queued: "Queued", running: "Running", completed: "Completed", failed: "Failed" })[status] ?? status

const syncClass = (status: string): string =>
  ({ queued: "warn", running: "warn", completed: "ok", failed: "fail" })[status] ?? ""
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
.details {
  min-width: 16rem;
  font-size: 0.875rem;
  line-height: 1.45;
  overflow-wrap: anywhere;
}
.error-msg {
  color: var(--danger);
}
.muted {
  color: var(--p-text-muted-color);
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
