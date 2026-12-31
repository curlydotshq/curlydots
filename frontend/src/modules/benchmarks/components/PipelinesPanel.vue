<template>
  <div class="pipelines-panel">
    <div class="panel-toolbar">
      <Button
        v-for="preset in setup.presets"
        :key="preset.key"
        :label="`New: ${preset.name}`"
        icon="pi pi-plus"
        severity="secondary"
        @click="openEditor(draftFromPreset(preset))"
      />
    </div>
    <p class="muted intro">
      Presets cover three OpenAI translators (Terra 6.1, Sol 6.1, Luna 6), each alone or followed by a Terra 6.1 review
      stage. The judge is chosen separately when a run starts. Every field stays editable.
      Prices are base input/output rates and are only used when you enter them; cost
      stays unknown without them, and also when a call reports cached-input or reasoning tokens, which have no separate rate here.
    </p>

    <Message v-if="statusMessage" :severity="statusSeverity" :closable="false" class="page-message">
      {{ statusMessage }}
    </Message>

    <div v-if="pipelines.length === 0" class="page-state">
      <i class="pi pi-sitemap" />
      <h3>No pipelines yet</h3>
      <p>Create one from a preset above.</p>
    </div>

    <div v-else class="pipeline-list">
      <article v-for="pipeline in pipelines" :key="pipeline.id" class="pipeline-card">
        <header>
          <div>
            <h3>{{ pipeline.name }}</h3>
            <span class="muted">Version {{ pipeline.version }}<template v-if="pipeline.description"> · {{ pipeline.description }}</template></span>
          </div>
          <div class="actions">
            <Button label="Edit" size="small" severity="secondary" text @click="openEditor(draftForEdit(pipeline))" />
            <Button label="Duplicate" size="small" severity="secondary" text @click="openEditor(draftForDuplicate(pipeline))" />
            <Button label="Delete" size="small" severity="danger" text @click="pipelinePendingDeletion = pipeline" />
          </div>
        </header>
        <ol class="stages">
          <li v-for="(stage, index) in pipeline.stages" :key="index">
            <Tag :value="stage.role === 'translate' ? 'Translate' : 'Review & revise'" severity="secondary" />
            <span class="stage-model">{{ stage.provider }} / {{ stage.model }}</span>
            <Tag
              v-if="!isProviderConfigured(stage.provider)"
              value="provider not configured"
              severity="warn"
            />
            <span class="muted">
              {{ stage.input_price_per_million === null || stage.output_price_per_million === null
                ? "rates unknown"
                : `$${stage.input_price_per_million} in / $${stage.output_price_per_million} out per 1M tokens` }}
            </span>
          </li>
        </ol>
      </article>
    </div>

    <PipelineEditorDialog
      v-model:visible="isEditorVisible"
      :team-slug="teamSlug"
      :setup="setup"
      :initial-draft="editorDraft"
      @saved="handleSaved"
    />

    <Dialog
      :visible="pipelinePendingDeletion !== null"
      modal
      header="Delete pipeline"
      :style="{ width: '26rem' }"
      @update:visible="handleDeleteDialogVisible"
    >
      <p>
        Delete <strong>{{ pipelinePendingDeletion?.name }}</strong>? Existing runs keep their frozen copy of this configuration.
      </p>
      <template #footer>
        <Button label="Cancel" severity="secondary" text @click="pipelinePendingDeletion = null" />
        <Button label="Delete" severity="danger" :loading="isDeleting" @click="handleDelete" />
      </template>
    </Dialog>
  </div>
</template>

<script setup lang="ts">
import { ref } from "vue";
import Button from "primevue/button";
import Dialog from "primevue/dialog";
import Message from "primevue/message";
import Tag from "primevue/tag";
import PipelineEditorDialog from "./PipelineEditorDialog.vue";
import { deletePipeline } from "../api/benchmarks";
import { readApiError } from "../logic/apiErrors";
import { draftForDuplicate, draftForEdit, draftFromPreset } from "../logic/pipelineDraft";
import type { PipelineDraft } from "../logic/pipelineDraft";
import type { BenchmarkPipeline, BenchmarkSetup } from "../types";

interface Props {
    teamSlug: string;
    setup: BenchmarkSetup;
    pipelines: BenchmarkPipeline[];
}

type Emits = (event: "changed") => void;

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const isEditorVisible = ref(false);
const editorDraft = ref<PipelineDraft | null>(null);
const pipelinePendingDeletion = ref<BenchmarkPipeline | null>(null);
const isDeleting = ref(false);
const statusMessage = ref<string | null>(null);
const statusSeverity = ref<"success" | "error">("success");

const isProviderConfigured = (provider: string): boolean =>
    props.setup.providers.some((candidate) => candidate.key === provider && candidate.configured);

const openEditor = (draft: PipelineDraft): void => {
    editorDraft.value = draft;
    statusMessage.value = null;
    isEditorVisible.value = true;
};

const handleSaved = (message: string): void => {
    statusMessage.value = message;
    statusSeverity.value = "success";
    emit("changed");
};

const handleDeleteDialogVisible = (visible: boolean): void => {
    if (!visible) {
        pipelinePendingDeletion.value = null;
    }
};

const handleDelete = async (): Promise<void> => {
    if (!pipelinePendingDeletion.value) {
        return;
    }

    isDeleting.value = true;

    try {
        const response = await deletePipeline(props.teamSlug, pipelinePendingDeletion.value.id);
        statusMessage.value = response.message ?? "Pipeline deleted.";
        statusSeverity.value = "success";
        pipelinePendingDeletion.value = null;
        emit("changed");
    } catch (error) {
        const details = await readApiError(error, "Failed to delete the pipeline.");
        statusMessage.value = details.message;
        statusSeverity.value = "error";
    } finally {
        isDeleting.value = false;
    }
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

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.9375rem;
    margin: 0;
}

code {
    font-family: var(--font-mono);
    font-size: 0.875rem;
}

.intro {
    max-width: 80ch;
    padding: 1.25rem var(--page-gutter);
}

.pipeline-list {
    border-top: 1px solid var(--p-content-border-color);
}

.pipeline-card {
    display: flex;
    flex-direction: column;
    gap: 1rem;
    padding: 1.5rem var(--page-gutter);
    border-bottom: 1px solid var(--p-content-border-color);
}

.pipeline-card header {
    display: flex;
    justify-content: space-between;
    gap: 0.5rem;
    flex-wrap: wrap;
}

.pipeline-card h3 {
    margin: 0;
    font-size: 1rem;
    font-weight: 500;
}

.actions {
    display: flex;
    gap: 0.25rem;
}

.stages {
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
}

.stages li {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
}

.stage-model {
    font-family: var(--font-mono);
    font-size: 0.9375rem;
    overflow-wrap: anywhere;
}
</style>
