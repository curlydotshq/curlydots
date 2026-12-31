<template>
  <AppPage
    title="Translation benchmarks"
    description="Evaluate translation pipelines on frozen en↔de cases. Model judgments are provisional until a person reviews them."
  >
    <template #actions>
      <Button
        label="Refresh"
        icon="pi pi-refresh"
        severity="secondary"
        :loading="isLoading"
        @click="loadAll()"
      />
    </template>

    <div v-if="isLoading && !setup" class="page-state">
      <ProgressSpinner />
    </div>

    <div v-else-if="loadError && !setup" class="page-state" role="alert">
      <p>{{ loadError }}</p>
      <Button label="Retry" severity="secondary" @click="loadAll()" />
    </div>

    <template v-else-if="setup">
      <Message v-if="loadError" severity="error" :closable="false" class="page-message">
        {{ loadError }}
      </Message>

      <BenchmarkOverview
        :setup="setup"
        :datasets="datasets"
        :pipelines="pipelines"
        :runs="runs"
        @open-run="openRun"
      />

      <Tabs v-model:value="activeTab" class="benchmark-tabs">
        <TabList>
          <Tab value="datasets">Datasets</Tab>
          <Tab value="pipelines">Pipelines</Tab>
          <Tab value="runs">Runs</Tab>
        </TabList>
        <TabPanels>
          <TabPanel value="datasets">
            <DatasetsPanel
              :team-slug="teamSlug"
              :setup="setup"
              :datasets="datasets"
              @changed="reloadDatasets()"
            />
          </TabPanel>
          <TabPanel value="pipelines">
            <PipelinesPanel
              :team-slug="teamSlug"
              :setup="setup"
              :pipelines="pipelines"
              @changed="reloadPipelines()"
            />
          </TabPanel>
          <TabPanel value="runs">
            <RunsPanel
              v-model:blind="isBlind"
              :team-slug="teamSlug"
              :setup="setup"
              :runs="runs"
              :datasets="datasets"
              :pipelines="pipelines"
              @changed="reloadRuns()"
              @open-run="openRun"
            />
          </TabPanel>
        </TabPanels>
      </Tabs>
    </template>

    <RunDetailDrawer
      v-model:blind="isBlind"
      :run-id="openRunId"
      :team-slug="teamSlug"
      @close="openRunId = null"
      @changed="reloadAfterRunChange()"
    />
  </AppPage>
</template>

<script setup lang="ts">
import AppPage from "../../../components/AppPage.vue";
import { computed, ref, watch } from "vue";
import { useRoute } from "vue-router";
import Button from "primevue/button";
import Message from "primevue/message";
import ProgressSpinner from "primevue/progressspinner";
import Tabs from "primevue/tabs";
import TabList from "primevue/tablist";
import Tab from "primevue/tab";
import TabPanels from "primevue/tabpanels";
import TabPanel from "primevue/tabpanel";
import BenchmarkOverview from "../components/BenchmarkOverview.vue";
import DatasetsPanel from "../components/DatasetsPanel.vue";
import PipelinesPanel from "../components/PipelinesPanel.vue";
import RunsPanel from "../components/RunsPanel.vue";
import RunDetailDrawer from "../components/RunDetailDrawer.vue";
import useBenchmarkWorkspace from "../logic/useBenchmarkWorkspace";

const route = useRoute();

const teamSlug = computed(() =>
    typeof route.params.teamSlug === "string" ? route.params.teamSlug : "",
);

const activeTab = ref("datasets");
const openRunId = ref<string | null>(null);
const isBlind = ref(false);

const {
    setup,
    datasets,
    pipelines,
    runs,
    isLoading,
    loadError,
    loadAll,
    reloadDatasets,
    reloadPipelines,
    reloadRuns,
    reloadAfterRunChange,
} = useBenchmarkWorkspace(teamSlug);

const openRun = (runId: string): void => {
    openRunId.value = runId;
};

watch(teamSlug, () => {
    openRunId.value = null;
});
</script>

<style scoped>
.benchmark-tabs :deep(.p-tabpanels) {
    padding: 0;
    background: transparent;
}
.benchmark-tabs :deep(.p-tablist-content) {
    background: var(--p-surface-900);
}
</style>
