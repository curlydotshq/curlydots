<template>
  <div class="datasets-panel">
    <div class="panel-toolbar">
      <Button label="Import JSON / JSONL" icon="pi pi-upload" @click="showImportDialog = true" />
      <Button
        label="Add case"
        icon="pi pi-plus"
        severity="secondary"
        :disabled="!selectedDataset"
        @click="showCaseDialog = true"
      />
    </div>

    <Message v-if="statusMessage" :severity="statusSeverity" :closable="false" class="page-message">
      {{ statusMessage }}
    </Message>

    <div v-if="datasets.length === 0" class="page-state">
      <i class="pi pi-database" />
      <h3>No datasets yet</h3>
      <p>
        Import your own cases.
        Benchmark data is separate from your project translations.
      </p>
    </div>

    <div v-else class="datasets-layout">
      <aside class="dataset-list">
        <button
          v-for="dataset in datasets"
          :key="dataset.id"
          type="button"
          class="dataset-item"
          :class="{ active: dataset.id === selectedDatasetId }"
          @click="selectedDatasetId = dataset.id"
        >
          <span class="dataset-name">{{ dataset.name }}</span>
          <span class="dataset-meta">v{{ dataset.version }} · {{ dataset.case_count }} cases</span>
          <Tag
            :value="referenceStatusLabel(dataset.reference_status)"
            :severity="dataset.reference_status === 'human_verified' ? 'secondary' : 'warn'"
          />
        </button>
      </aside>

      <section v-if="selectedDataset" class="dataset-detail">
        <header class="detail-header">
          <div>
            <h2>{{ selectedDataset.name }}</h2>
            <p v-if="selectedDataset.description" class="muted">{{ selectedDataset.description }}</p>
          </div>
          <Tag :value="`Version ${selectedDataset.version}`" severity="secondary" class="version-tag" />
        </header>

        <dl class="dataset-facts">
          <div>
            <dt>References</dt>
            <dd>
              {{ selectedDataset.reference_counts.human_verified }} human-verified ·
              {{ selectedDataset.reference_counts.unverified }} awaiting verification
            </dd>
          </div>
          <div>
            <dt>Directions</dt>
            <dd>{{ countsLabel(selectedDataset.directions, directionLabel) }}</dd>
          </div>
          <div>
            <dt>Splits</dt>
            <dd>{{ countsLabel(selectedDataset.splits, (split) => split) }}</dd>
          </div>
          <div>
            <dt>License</dt>
            <dd>{{ selectedDataset.license ?? "Not specified" }}</dd>
          </div>
          <div v-if="selectedDataset.source_url">
            <dt>Source</dt>
            <dd>
              <a
                :href="selectedDataset.source_url"
                :title="selectedDataset.source_url"
                target="_blank"
                rel="noopener noreferrer"
              >{{ sourceUrlLabel(selectedDataset.source_url) }}</a>
            </dd>
          </div>
          <div v-if="selectedDataset.provenance">
            <dt>Provenance</dt>
            <dd>{{ selectedDataset.provenance }}</dd>
          </div>
        </dl>

        <details class="changelog">
          <summary>Version history ({{ selectedDataset.changelog.length }})</summary>
          <ol>
            <li v-for="entry in selectedDataset.changelog" :key="`${entry.version}-${entry.at}`">
              <strong>v{{ entry.version }}</strong> {{ entry.summary }}
              <span class="muted">{{ entry.user_name ?? "System" }} · {{ formatDateTime(entry.at) }}</span>
            </li>
          </ol>
        </details>

        <DatasetCasesTable
          :team-slug="teamSlug"
          :dataset-id="selectedDataset.id"
          :refresh-key="refreshKey"
          :dataset-version="selectedDataset.version"
          @changed="handleChanged"
        />
      </section>
    </div>

    <DatasetImportDialog
      v-model:visible="showImportDialog"
      :team-slug="teamSlug"
      :setup="setup"
      :selected-dataset="selectedDataset"
      @imported="handleImported"
    />
    <DatasetCaseDialog
      v-if="selectedDataset"
      v-model:visible="showCaseDialog"
      :team-slug="teamSlug"
      :dataset="selectedDataset"
      @created="handleChanged('Case added. The dataset version was increased.')"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from "vue";
import Button from "primevue/button";
import Message from "primevue/message";
import Tag from "primevue/tag";
import DatasetCasesTable from "./DatasetCasesTable.vue";
import DatasetImportDialog from "./DatasetImportDialog.vue";
import DatasetCaseDialog from "./DatasetCaseDialog.vue";
import { directionLabel, formatDateTime, sourceUrlLabel } from "../logic/format";
import type { BenchmarkDataset, BenchmarkSetup } from "../types";

interface Props {
    teamSlug: string;
    setup: BenchmarkSetup;
    datasets: BenchmarkDataset[];
}

type Emits = (event: "changed") => void;

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const selectedDatasetId = ref<string | null>(null);
const showImportDialog = ref(false);
const showCaseDialog = ref(false);
const statusMessage = ref<string | null>(null);
const statusSeverity = ref<"success" | "error">("success");
const refreshKey = ref(0);

const selectedDataset = computed(
    () => props.datasets.find((dataset) => dataset.id === selectedDatasetId.value) ?? null,
);

watch(
    () => props.datasets,
    (datasets) => {
        if (!datasets.some((dataset) => dataset.id === selectedDatasetId.value)) {
            selectedDatasetId.value = datasets[0]?.id ?? null;
        }
    },
    { immediate: true },
);

watch(
    () => props.teamSlug,
    () => {
        statusMessage.value = null;
        selectedDatasetId.value = null;
    },
);

const referenceStatusLabel = (status: BenchmarkDataset["reference_status"]): string => {
    if (status === "human_verified") {
        return "Human-verified";
    }

    if (status === "mixed") {
        return "Partly verified";
    }

    return status === "none" ? "No references" : "Awaiting verification";
};

const countsLabel = (counts: Record<string, number>, label: (key: string) => string): string => {
    const entries = Object.entries(counts);
    return entries.length === 0 ? "—" : entries.map(([key, count]) => `${label(key)}: ${count}`).join(" · ");
};

const showStatus = (message: string, severity: "success" | "error" = "success"): void => {
    statusMessage.value = message;
    statusSeverity.value = severity;
};

const handleChanged = (message?: string): void => {
    refreshKey.value += 1;
    if (message) {
        showStatus(message);
    }
    emit("changed");
};

const handleImported = (dataset: BenchmarkDataset, message: string): void => {
    selectedDatasetId.value = dataset.id;
    handleChanged(message);
};
</script>

<style scoped>
.panel-toolbar {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.75rem;
    min-height: var(--bar-height);
    box-sizing: border-box;
    padding: 0.625rem var(--page-gutter);
    border-bottom: 1px solid var(--p-content-border-color);
}

.datasets-layout {
    display: grid;
    grid-template-columns: 18rem minmax(0, 1fr);
}

.dataset-list {
    border-right: 1px solid var(--p-content-border-color);
}

.dataset-item {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.5rem;
    width: 100%;
    padding: 1.25rem var(--page-gutter);
    border: 0;
    border-bottom: 1px solid var(--p-content-border-color);
    background: transparent;
    color: var(--p-text-color);
    text-align: left;
    cursor: pointer;
    font: inherit;
}

.dataset-item.active {
    background: var(--p-content-hover-background);
    box-shadow: inset 2px 0 0 var(--p-primary-color);
}

.version-tag {
    white-space: nowrap;
    flex-shrink: 0;
    align-self: flex-start;
}

.dataset-name {
    font-weight: 500;
}

.dataset-meta,
.muted {
    font-size: 0.9375rem;
    color: var(--p-text-muted-color);
}

.dataset-detail {
    display: flex;
    flex-direction: column;
    gap: 1.5rem;
    min-width: 0;
    padding-top: 1.5rem;
}

.detail-header,
.dataset-facts,
.changelog {
    margin: 0;
    padding-inline: var(--page-gutter);
}

.detail-header {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
}

.detail-header h2 {
    margin: 0;
    font-size: 1.125rem;
    font-weight: 500;
}

.dataset-facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 1.25rem;
}

.dataset-facts dt {
    color: var(--p-text-muted-color);
}

.dataset-facts dd {
    margin: 0.125rem 0 0 0;
    overflow-wrap: anywhere;
}

.changelog summary {
    cursor: pointer;
    color: var(--p-text-muted-color);
}

.changelog ol {
    margin: 0.5rem 0 0 0;
    padding-left: 1.25rem;
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
}

@media (max-width: 900px) {
    .datasets-layout {
        grid-template-columns: 1fr;
    }

    .dataset-list {
        border-right: 0;
    }
}
</style>
