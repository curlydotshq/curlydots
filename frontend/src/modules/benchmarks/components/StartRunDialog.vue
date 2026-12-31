<template>
  <Dialog
    :visible="visible"
    modal
    header="Start benchmark run"
    :style="{ width: '44rem' }"
    :breakpoints="{ '960px': '95vw' }"
    @update:visible="emit('update:visible', $event)"
  >
    <div class="run-form">
      <div class="grid">
        <div class="field">
          <label for="run-dataset">Dataset</label>
          <Select
            v-model="form.dataset_id"
            input-id="run-dataset"
            :options="datasets"
            option-label="name"
            option-value="id"
            placeholder="Choose dataset"
          />
          <small v-if="selectedDataset" class="muted">
            v{{ selectedDataset.version }} · {{ selectedDataset.case_count }} cases ·
            {{ selectedDataset.reference_counts.unverified }} references awaiting verification
          </small>
        </div>
        <div class="field">
          <label for="run-pipeline">Pipeline</label>
          <Select
            v-model="form.pipeline_id"
            input-id="run-pipeline"
            :options="pipelines"
            option-label="name"
            option-value="id"
            placeholder="Choose pipeline"
          />
          <small v-if="selectedPipeline && hasUnknownRates(selectedPipeline.stages)" class="muted">
            Some stage rates are unknown, so cost will be reported as unknown.
          </small>
        </div>
        <div class="field">
          <label id="run-split-label">Split</label>
          <SelectButton
            v-model="form.split"
            :options="splitOptions"
            option-label="label"
            option-value="value"
            :allow-empty="false"
            aria-labelledby="run-split-label"
          />
          <small v-if="form.split === 'dev'" class="warn">
            Dev cases are for tuning prompts. Report final numbers on the test holdout.
          </small>
        </div>
        <div class="field">
          <label for="run-direction">Direction</label>
          <Select
            v-model="form.direction"
            input-id="run-direction"
            :options="directionOptions"
            option-label="label"
            option-value="value"
          />
        </div>
        <div class="field">
          <label for="run-max-cases">Max cases</label>
          <InputNumber
            v-model="form.max_cases"
            input-id="run-max-cases"
            :min="1"
            :max="setup.limits.max_cases_per_run"
            show-buttons
          />
          <small class="muted">Each case makes one request per stage plus one judge request. Max {{ setup.limits.max_cases_per_run }}.</small>
        </div>
      </div>

      <h4>Judge</h4>
      <div class="grid">
        <div class="field">
          <label for="run-judge-provider">Provider</label>
          <Select
            v-model="form.judge_provider"
            input-id="run-judge-provider"
            :options="providerOptions"
            option-label="label"
            option-value="value"
          />
        </div>
        <div class="field">
          <label for="run-judge-model">Model id</label>
          <InputText id="run-judge-model" v-model="form.judge_model" maxlength="120" />
        </div>
        <div class="field">
          <label for="run-judge-input">Base input $ / 1M tokens</label>
          <InputNumber v-model="form.judge_input_price_per_million" input-id="run-judge-input" :min="0" :max-fraction-digits="4" placeholder="unknown" />
        </div>
        <div class="field">
          <label for="run-judge-output">Base output $ / 1M tokens</label>
          <InputNumber v-model="form.judge_output_price_per_million" input-id="run-judge-output" :min="0" :max-fraction-digits="4" placeholder="unknown" />
        </div>
      </div>
      <p class="muted">
        The judge sees the source, requirements, references (as examples, not an exhaustive list) and the final candidate, but never which model produced it.
        Rubric {{ setup.rubric_version }}. Rates are base input/output rates; cost stays unknown for calls that report
        cached-input or reasoning tokens.
      </p>

      <Message v-if="!setup.queue.supports_async" severity="warn" :closable="false">
        {{ setup.queue.unsupported_reason }}
      </Message>
      <Message v-if="unconfiguredProviders.length > 0" severity="warn" :closable="false">
        Not configured on the server: {{ unconfiguredProviders.join(", ") }}. The run will be rejected until credentials are added.
      </Message>
      <Message v-if="errorMessage" severity="error" :closable="false">{{ errorMessage }}</Message>
    </div>

    <template #footer>
      <Button label="Cancel" severity="secondary" text @click="emit('update:visible', false)" />
      <Button
        label="Run benchmark"
        icon="pi pi-play"
        :loading="isSubmitting"
        :disabled="!setup.queue.supports_async || !form.dataset_id || !form.pipeline_id || form.judge_model.trim() === ''"
        @click="handleSubmit"
      />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from "vue";
import Button from "primevue/button";
import Dialog from "primevue/dialog";
import InputNumber from "primevue/inputnumber";
import InputText from "primevue/inputtext";
import Message from "primevue/message";
import Select from "primevue/select";
import SelectButton from "primevue/selectbutton";
import { startRun } from "../api/benchmarks";
import type { RunPayload } from "../api/benchmarks";
import { listFieldErrors, readApiError } from "../logic/apiErrors";
import { hasUnknownRates } from "../logic/pipelineDraft";
import type { BenchmarkDataset, BenchmarkPipeline, BenchmarkRun, BenchmarkSetup } from "../types";

interface Props {
    visible: boolean;
    teamSlug: string;
    setup: BenchmarkSetup;
    datasets: BenchmarkDataset[];
    pipelines: BenchmarkPipeline[];
}

interface Emits {
    (event: "update:visible", value: boolean): void;
    (event: "started", run: BenchmarkRun, message: string): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const splitOptions = [
    { label: "test (holdout)", value: "test" },
    { label: "dev", value: "dev" },
];
const directionOptions = [
    { label: "All directions", value: "all" },
    { label: "EN → DE", value: "en-de" },
    { label: "DE → EN", value: "de-en" },
];

const defaultForm = (): RunPayload => ({
    dataset_id: props.datasets[0]?.id ?? "",
    pipeline_id: props.pipelines[0]?.id ?? "",
    judge_provider: props.setup.default_provider,
    judge_model: props.setup.default_model,
    judge_input_price_per_million: null,
    judge_output_price_per_million: null,
    split: "test",
    direction: "all",
    max_cases: props.setup.limits.default_cases_per_run,
});

const form = reactive<RunPayload>(defaultForm());
const isSubmitting = ref(false);
const errorMessage = ref<string | null>(null);

const selectedDataset = computed(() => props.datasets.find((dataset) => dataset.id === form.dataset_id) ?? null);
const selectedPipeline = computed(() => props.pipelines.find((pipeline) => pipeline.id === form.pipeline_id) ?? null);

const providerOptions = computed(() =>
    props.setup.providers.map((provider) => ({
        label: provider.configured ? provider.key : `${provider.key} (not configured)`,
        value: provider.key,
    })),
);

const unconfiguredProviders = computed(() => {
    const used = new Set([form.judge_provider, ...(selectedPipeline.value?.stages.map((stage) => stage.provider) ?? [])]);
    return [...used].filter((provider) => !props.setup.providers.some((candidate) => candidate.key === provider && candidate.configured));
});

watch(
    () => props.visible,
    (visible) => {
        if (visible) {
            Object.assign(form, defaultForm());
            errorMessage.value = null;
        }
    },
);

const handleSubmit = async (): Promise<void> => {
    isSubmitting.value = true;
    errorMessage.value = null;

    try {
        const response = await startRun(props.teamSlug, { ...form, judge_model: form.judge_model.trim() });
        emit("started", response.data, response.message ?? "Run queued.");
        emit("update:visible", false);
    } catch (error) {
        const details = await readApiError(error, "Failed to start the run.");
        const fieldMessages = listFieldErrors(details.fieldErrors);
        errorMessage.value = fieldMessages.length > 1 ? fieldMessages.join(" ") : details.message;
    } finally {
        isSubmitting.value = false;
    }
};
</script>

<style scoped>
.run-form {
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
}

.run-form h4 {
    margin: 0.5rem 0 0 0;
}

.grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.75rem;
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

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.9375rem;
    margin: 0;
}

.warn {
    color: var(--attention);
}

@media (max-width: 720px) {
    .grid {
        grid-template-columns: 1fr;
    }
}
</style>
