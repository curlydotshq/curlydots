<template>
  <Dialog
    :visible="visible"
    modal
    :header="draft.id ? 'Edit pipeline' : 'New pipeline'"
    :style="{ width: '56rem' }"
    :breakpoints="{ '960px': '95vw' }"
    @update:visible="emit('update:visible', $event)"
  >
    <div class="editor">
      <div class="grid">
        <div class="field">
          <label for="pipeline-name">Name</label>
          <InputText id="pipeline-name" v-model="draft.name" maxlength="120" />
        </div>
        <div class="field">
          <label for="pipeline-description">Description</label>
          <InputText id="pipeline-description" v-model="draft.description" maxlength="1000" />
        </div>
      </div>
      <Message v-if="draft.id" severity="info" :closable="false" size="small">
        Saving creates a new pipeline version. Runs that already started keep their original configuration.
      </Message>

      <section v-for="(stage, index) in draft.stages" :key="index" class="stage">
        <header class="stage-header">
          <strong>Stage {{ index + 1 }} · {{ stage.role === "translate" ? "Translate" : "Review & revise previous draft" }}</strong>
          <Button
            v-if="index > 0"
            label="Remove"
            icon="pi pi-trash"
            size="small"
            severity="danger"
            text
            @click="removeStage(index)"
          />
        </header>
        <div class="grid grid--stage">
          <div class="field">
            <label :for="`stage-provider-${index}`">Provider</label>
            <Select
              :input-id="`stage-provider-${index}`"
              v-model="stage.provider"
              :options="providerOptions"
              option-label="label"
              option-value="value"
            />
          </div>
          <div class="field">
            <label :for="`stage-model-${index}`">Model id</label>
            <InputText :id="`stage-model-${index}`" v-model="stage.model" maxlength="120" placeholder="e.g. gpt-5.1" />
          </div>
          <div class="field">
            <label :for="`stage-input-${index}`">Base input $ / 1M tokens</label>
            <InputNumber
              v-model="stage.input_price_per_million"
              :input-id="`stage-input-${index}`"
              :min="0"
              :max="10000"
              :max-fraction-digits="4"
              placeholder="unknown"
            />
          </div>
          <div class="field">
            <label :for="`stage-output-${index}`">Base output $ / 1M tokens</label>
            <InputNumber
              v-model="stage.output_price_per_million"
              :input-id="`stage-output-${index}`"
              :min="0"
              :max="10000"
              :max-fraction-digits="4"
              placeholder="unknown"
            />
          </div>
        </div>
        <div class="field">
          <label :for="`stage-instructions-${index}`">Custom instructions</label>
          <Textarea
            :id="`stage-instructions-${index}`"
            :model-value="stage.instructions ?? ''"
            rows="2"
            maxlength="4000"
            @update:model-value="(value: string | undefined) => (stage.instructions = value && value.trim() !== '' ? value : null)"
          />
        </div>
      </section>

      <Button
        v-if="draft.stages.length < setup.limits.max_stages"
        label="Add review stage"
        icon="pi pi-plus"
        severity="secondary"
        text
        @click="addReviewStage"
      />
      <p class="muted">
        Stages see the source, requirements, context and the previous draft only. References and judge output are never shown to them.
      </p>

      <Message v-if="problems.length > 0 && showProblems" severity="warn" :closable="false">
        <ul class="problem-list">
          <li v-for="problem in problems" :key="problem">{{ problem }}</li>
        </ul>
      </Message>
      <Message v-if="errorMessage" severity="error" :closable="false">{{ errorMessage }}</Message>
    </div>

    <template #footer>
      <Button label="Cancel" severity="secondary" text @click="emit('update:visible', false)" />
      <Button label="Save pipeline" :loading="isSaving" @click="handleSave" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { computed, ref, watch } from "vue";
import Button from "primevue/button";
import Dialog from "primevue/dialog";
import InputNumber from "primevue/inputnumber";
import InputText from "primevue/inputtext";
import Message from "primevue/message";
import Select from "primevue/select";
import Textarea from "primevue/textarea";
import { savePipeline } from "../api/benchmarks";
import { listFieldErrors, readApiError } from "../logic/apiErrors";
import { cloneDraft, emptyStage, stageRoleForIndex, stagesForSave, validatePipelineDraft } from "../logic/pipelineDraft";
import type { PipelineDraft } from "../logic/pipelineDraft";
import type { BenchmarkSetup } from "../types";

interface Props {
    visible: boolean;
    teamSlug: string;
    setup: BenchmarkSetup;
    initialDraft: PipelineDraft | null;
}

interface Emits {
    (event: "update:visible", value: boolean): void;
    (event: "saved", message: string): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const blankDraft = (): PipelineDraft => ({
    id: null,
    name: "",
    description: "",
    stages: [emptyStage("translate", props.setup.default_provider, props.setup.default_model)],
});

const draft = ref<PipelineDraft>(blankDraft());
const isSaving = ref(false);
const showProblems = ref(false);
const errorMessage = ref<string | null>(null);

const providerOptions = computed(() =>
    props.setup.providers.map((provider) => ({
        label: provider.configured ? provider.key : `${provider.key} (not configured)`,
        value: provider.key,
    })),
);

const problems = computed(() =>
    validatePipelineDraft(
        draft.value,
        props.setup.providers.map((provider) => provider.key),
        props.setup.limits.max_stages,
    ),
);

watch(
    () => props.visible,
    (visible) => {
        if (!visible) {
            return;
        }

        draft.value = cloneDraft(props.initialDraft ?? blankDraft());
        showProblems.value = false;
        errorMessage.value = null;
    },
);

const addReviewStage = (): void => {
    const [previous] = draft.value.stages.slice(-1);
    draft.value.stages.push(
        emptyStage(
            stageRoleForIndex(draft.value.stages.length),
            previous?.provider ?? props.setup.default_provider,
            previous?.model ?? props.setup.default_model,
        ),
    );
};

const removeStage = (index: number): void => {
    draft.value.stages.splice(index, 1);
    for (const [stageIndex, stage] of draft.value.stages.entries()) {
        stage.role = stageRoleForIndex(stageIndex);
    }
};

const handleSave = async (): Promise<void> => {
    showProblems.value = true;
    errorMessage.value = null;

    if (problems.value.length > 0) {
        return;
    }

    isSaving.value = true;

    try {
        const response = await savePipeline(props.teamSlug, draft.value.id, {
            name: draft.value.name.trim(),
            description: draft.value.description.trim() || null,
            stages: stagesForSave(draft.value.stages),
        });

        emit("saved", response.message ?? "Pipeline saved.");
        emit("update:visible", false);
    } catch (error) {
        const details = await readApiError(error, "Failed to save the pipeline.");
        const fieldMessages = listFieldErrors(details.fieldErrors);
        errorMessage.value = fieldMessages.length > 1 ? fieldMessages.join(" ") : details.message;
    } finally {
        isSaving.value = false;
    }
};
</script>

<style scoped>
.editor {
    display: flex;
    flex-direction: column;
    gap: 1rem;
}

.grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.75rem;
}

.grid--stage {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 0.8fr) minmax(0, 0.8fr);
    align-items: end;
}

.grid--stage :deep(.p-inputnumber-input) {
    width: 100%;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}

.field label {
    font-weight: 600;
    font-size: 0.9375rem;
}

.stage {
    border: 1px solid var(--p-content-border-color);
    border-radius: var(--p-content-border-radius);
    padding: 0.9rem 1rem;
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
}

.stage-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.9375rem;
    margin: 0;
}

.problem-list {
    margin: 0;
    padding-left: 1.25rem;
}

@media (max-width: 860px) {
    .grid,
    .grid--stage {
        grid-template-columns: 1fr;
    }
}
</style>
