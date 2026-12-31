<template>
  <section class="overview">
    <div class="stat-strip">
      <div>
        <span class="stat-label">Datasets</span>
        <strong class="stat-value">{{ datasets.length }}</strong>
        <span class="stat-hint">{{ totalCases }} cases total</span>
      </div>
      <div>
        <span class="stat-label">Pipelines</span>
        <strong class="stat-value">{{ pipelines.length }}</strong>
        <span class="stat-hint">Max {{ setup.limits.max_stages }} stages each</span>
      </div>
      <div>
        <span class="stat-label">Runs</span>
        <strong class="stat-value">{{ runs.length }}</strong>
        <span class="stat-hint">{{ activeRuns.length }} in progress</span>
      </div>
      <div class="wide">
        <span class="stat-label">Latest completed run</span>
        <template v-if="latestRun">
          <div class="latest-run">
            <div>
              <strong class="stat-value">{{ formatShare(latestRun.summary.effective.acceptable_rate) }}</strong>
              <span class="stat-hint">acceptable</span>
            </div>
            <div>
              <strong
                class="stat-value"
                :class="{ danger: (latestRun.summary.effective.major_or_critical_rate ?? 0) > 0 }"
              >{{ formatShare(latestRun.summary.effective.major_or_critical_rate) }}</strong>
              <span class="stat-hint">major or critical</span>
            </div>
            <Button label="Open" size="small" severity="secondary" text @click="emit('open-run', latestRun.id)" />
          </div>
          <span class="stat-hint">
            {{ latestRun.summary.total }} cases · {{ latestRun.dataset.name }} v{{ latestRun.dataset_version }} ·
            {{ latestRun.summary.reviewed }} of {{ latestRun.summary.total }} human-reviewed
            <template v-if="latestRun.summary.reviewed < latestRun.summary.total">(provisional)</template>
          </span>
        </template>
        <span v-else class="stat-hint">No completed runs yet. Numbers appear only after a real run finishes.</span>
      </div>
    </div>

    <div v-if="openChecklistItems.length > 0" class="page-section">
      <h2>Before your first run</h2>
      <ul class="checklist">
        <li v-for="item in checklist" :key="item.key" :class="{ done: item.done }">
          <i :class="item.done ? 'pi pi-check' : 'pi pi-circle'" />
          <div>
            <strong>{{ item.label }}</strong>
            <p v-if="!item.done">{{ item.hint }}</p>
          </div>
        </li>
      </ul>
    </div>

    <div class="setup-meta">
      <div class="providers">
        <span class="meta-label">Providers</span>
        <span class="providers-summary">{{ configuredProviderCount }} of {{ setup.providers.length }} configured</span>
        <Button
          class="providers-toggle"
          :label="showAllProviders ? 'Hide providers' : 'Show providers'"
          size="small"
          severity="secondary"
          text
          :aria-expanded="showAllProviders"
          aria-controls="benchmark-provider-list"
          @click="showAllProviders = !showAllProviders"
        />
        <div id="benchmark-provider-list" class="provider-chips" :class="{ 'provider-chips--expanded': showAllProviders }">
          <Tag
            v-for="provider in setup.providers"
            :key="provider.key"
            :value="provider.key"
            severity="secondary"
            :class="{ unavailable: !provider.configured }"
            :icon="provider.configured ? 'pi pi-check' : 'pi pi-minus'"
            :title="provider.configured ? 'Credentials configured on the server' : 'Not configured on the server'"
          />
        </div>
      </div>
      <Message v-if="!setup.queue.supports_async" severity="warn" :closable="false" size="small" class="queue-unsupported">
        Runs cannot start: {{ setup.queue.unsupported_reason }}
      </Message>
      <Message v-else-if="activeRuns.length > 0" severity="info" :closable="false" size="small">
        Runs use the dedicated <code>{{ setup.queue.connection }}</code> connection ({{ setup.queue.driver }}, queue
        <code>{{ setup.queue.queue }}</code>, job timeout {{ setup.queue.job_timeout_seconds }} s, retry after
        {{ setup.queue.retry_after_seconds }} s). If progress does not move, start a worker:
        <code>{{ setup.queue.worker_command }}</code>
      </Message>
    </div>
  </section>
</template>

<script setup lang="ts">
import { computed, ref } from "vue";
import Button from "primevue/button";
import Message from "primevue/message";
import Tag from "primevue/tag";
import { formatShare } from "../logic/format";
import { configuredProviders, isRunActive, latestCompletedRun, setupChecklist } from "../logic/overview";
import type { BenchmarkDataset, BenchmarkPipeline, BenchmarkRun, BenchmarkSetup } from "../types";

interface Props {
    setup: BenchmarkSetup;
    datasets: BenchmarkDataset[];
    pipelines: BenchmarkPipeline[];
    runs: BenchmarkRun[];
}

type Emits = (event: "open-run", runId: string) => void;

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const totalCases = computed(() => {
    let total = 0;
    for (const dataset of props.datasets) {
        total += dataset.case_count;
    }
    return total;
});
const activeRuns = computed(() => props.runs.filter(isRunActive));
const latestRun = computed(() => latestCompletedRun(props.runs));
const checklist = computed(() => setupChecklist(props.setup, props.datasets, props.pipelines));
const openChecklistItems = computed(() => checklist.value.filter((item) => !item.done));
const configuredProviderCount = computed(() => configuredProviders(props.setup).length);
const showAllProviders = ref(false);
</script>

<style scoped>
.stat-strip {
    grid-template-columns: repeat(3, minmax(0, 1fr)) minmax(0, 2fr);
}

.danger {
    color: var(--attention);
}

.latest-run {
    display: flex;
    align-items: center;
    gap: 2rem;
}

.latest-run > div {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
}

.checklist {
    display: flex;
    flex-direction: column;
    gap: 1rem;
    margin: 1.25rem 0 0;
    padding: 0;
    list-style: none;
}

.checklist li {
    display: flex;
    align-items: baseline;
    gap: 0.75rem;
}

.checklist strong {
    font-weight: 500;
}

.checklist li.done {
    color: var(--p-text-muted-color);
}

.checklist p {
    margin: 0.125rem 0 0;
    color: var(--p-text-muted-color);
}

.setup-meta {
    display: flex;
    flex-direction: column;
    gap: 1rem;
    padding: 1.25rem var(--page-gutter);
    border-bottom: 1px solid var(--p-content-border-color);
}

.providers,
.provider-chips {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
}

.meta-label {
    margin-right: 0.5rem;
    color: var(--p-text-muted-color);
}

.unavailable {
    opacity: 0.6;
}

.providers-summary,
.providers-toggle {
    display: none;
}

@media (max-width: 1080px) {
    .stat-strip {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .wide {
        grid-column: 1 / -1;
    }
}

@media (max-width: 720px) {
    .stat-strip > * {
        padding: 1rem var(--page-gutter);
    }

    .stat-strip > :not(.wide) .stat-hint {
        display: none;
    }

    .providers-summary {
        display: inline;
        color: var(--p-text-muted-color);
    }

    .providers-toggle {
        display: inline-flex;
    }

    .provider-chips {
        display: none;
        flex-basis: 100%;
    }

    .provider-chips--expanded {
        display: flex;
    }
}
</style>
