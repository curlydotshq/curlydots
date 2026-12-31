<template>
  <Dialog
    :visible="visible"
    modal
    header="Import benchmark cases"
    :style="{ width: '52rem' }"
    :breakpoints="{ '960px': '95vw' }"
    @update:visible="emit('update:visible', $event)"
  >
    <div class="import-form">
      <div class="field">
        <label id="import-target-label">Target</label>
        <SelectButton
          v-model="target"
          :options="targetOptions"
          option-label="label"
          option-value="value"
          :allow-empty="false"
          aria-labelledby="import-target-label"
        />
        <small v-if="target === 'existing' && selectedDataset" class="muted">
          Cases are appended to “{{ selectedDataset.name }}” and its version increases. Existing case ids are never overwritten;
          a duplicate id rejects the whole import.
        </small>
      </div>

      <div v-if="target === 'new'" class="grid">
        <div class="field">
          <label for="import-name">Dataset name</label>
          <InputText id="import-name" v-model="metadata.name" placeholder="Or set dataset.name in the JSON file" />
        </div>
        <div class="field">
          <label for="import-license">License</label>
          <InputText id="import-license" v-model="metadata.license" placeholder="e.g. CC-BY-4.0" />
        </div>
        <div class="field">
          <label for="import-source">Source URL</label>
          <InputText id="import-source" v-model="metadata.source_url" placeholder="https://…" />
        </div>
        <div class="field">
          <label for="import-provenance">Provenance</label>
          <InputText id="import-provenance" v-model="metadata.provenance" placeholder="Where these cases come from" />
        </div>
      </div>

      <div class="field">
        <label id="import-format-label">Format</label>
        <SelectButton
          v-model="format"
          :options="['json', 'jsonl']"
          :allow-empty="false"
          aria-labelledby="import-format-label"
        />
      </div>

      <div class="field">
        <label for="import-file">Upload a file</label>
        <input id="import-file" type="file" accept=".json,.jsonl,.ndjson,application/json" @change="handleFileChange" />
        <small v-if="file" class="muted">{{ file.name }} ({{ Math.ceil(file.size / 1024) }} KB)</small>
      </div>

      <div class="field">
        <label for="import-content">…or paste content</label>
        <Textarea id="import-content" v-model="content" rows="7" :disabled="file !== null" class="mono" />
      </div>

      <details class="format-help">
        <summary>Format reference and sample</summary>
        <p>
          Each case needs <code>id</code> (stable, unique), <code>source_language</code> and <code>target_language</code>
          (<code>en</code>/<code>de</code>, different), <code>source</code> and at least one entry in <code>references</code>
          (string or <code>{ "text", "status", "provenance" }</code>). Optional: <code>domain</code>, <code>split</code>
          (<code>test</code> default or <code>dev</code>), <code>formality</code>, <code>instructions</code>, <code>context</code>,
          <code>code_context</code> and a flat <code>metadata</code> object (document, source, license…). References default to
          “unverified”. Limits: {{ Math.round(setup.limits.import_max_bytes / 1024) }} KB, {{ setup.limits.import_max_cases }} cases.
        </p>
        <pre class="mono">{{ sampleFor(format) }}</pre>
        <div class="sample-actions">
          <Button :label="`Download ${format} sample`" icon="pi pi-download" size="small" severity="secondary" @click="downloadSample(format)" />
          <Button label="Paste sample" size="small" severity="secondary" text :disabled="file !== null" @click="content = sampleFor(format)" />
        </div>
      </details>

      <Message v-if="errorMessage" severity="error" :closable="false">
        {{ errorMessage }}
        <ul v-if="fieldMessages.length > 1" class="error-list">
          <li v-for="message in fieldMessages" :key="message">{{ message }}</li>
        </ul>
      </Message>
    </div>

    <template #footer>
      <Button label="Cancel" severity="secondary" text @click="emit('update:visible', false)" />
      <Button label="Import" icon="pi pi-upload" :loading="isSubmitting" :disabled="!canSubmit" @click="handleSubmit" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from "vue";
import Button from "primevue/button";
import Dialog from "primevue/dialog";
import InputText from "primevue/inputtext";
import Message from "primevue/message";
import SelectButton from "primevue/selectbutton";
import Textarea from "primevue/textarea";
import { importDataset } from "../api/benchmarks";
import type { ImportPayload } from "../api/benchmarks";
import { listFieldErrors, readApiError } from "../logic/apiErrors";
import { downloadSample, inferImportFormat, sampleFor } from "../logic/importSample";
import type { ImportFormat } from "../logic/importSample";
import type { BenchmarkDataset, BenchmarkSetup } from "../types";

interface Props {
    visible: boolean;
    teamSlug: string;
    setup: BenchmarkSetup;
    selectedDataset: BenchmarkDataset | null;
}

interface Emits {
    (event: "update:visible", value: boolean): void;
    (event: "imported", dataset: BenchmarkDataset, message: string): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const target = ref<"new" | "existing">("new");
const format = ref<ImportFormat>("json");
const file = ref<File | null>(null);
const content = ref("");
const metadata = reactive({ name: "", license: "", source_url: "", provenance: "" });
const isSubmitting = ref(false);
const errorMessage = ref<string | null>(null);
const fieldMessages = ref<string[]>([]);

const targetOptions = computed(() => [
    { label: "New dataset", value: "new" },
    ...(props.selectedDataset ? [{ label: `Append to “${props.selectedDataset.name}”`, value: "existing" }] : []),
]);

const canSubmit = computed(() => !isSubmitting.value && (file.value !== null || content.value.trim() !== ""));

const reset = (): void => {
    target.value = "new";
    file.value = null;
    content.value = "";
    Object.assign(metadata, { name: "", license: "", source_url: "", provenance: "" });
    errorMessage.value = null;
    fieldMessages.value = [];
};

watch(
    () => props.visible,
    (visible) => {
        if (visible) {
            reset();
        }
    },
);

const handleFileChange = (event: Event): void => {
    const input = event.target as HTMLInputElement;
    const selected = input.files?.[0] ?? null;
    file.value = selected;
    errorMessage.value = null;

    if (selected) {
        const inferred = inferImportFormat(selected.name);
        if (inferred) {
            format.value = inferred;
        } else {
            errorMessage.value = "Unknown file type. Use .json, .jsonl or .ndjson.";
        }
    }
};

const buildPayload = (isNew: boolean): ImportPayload => {
    const payload: ImportPayload = { format: format.value };

    if (file.value) {
        payload.file = file.value;
    } else {
        payload.content = content.value;
    }

    if (isNew) {
        Object.assign(payload, metadata);
    }

    return payload;
};

const handleSubmit = async (): Promise<void> => {
    isSubmitting.value = true;
    errorMessage.value = null;
    fieldMessages.value = [];

    try {
        const isNew = target.value === "new";
        const targetDatasetId = isNew ? null : (props.selectedDataset?.id ?? null);
        const response = await importDataset(props.teamSlug, targetDatasetId, buildPayload(isNew));

        emit("imported", response.data, response.message ?? "Import complete.");
        emit("update:visible", false);
    } catch (error) {
        const details = await readApiError(error, "Import failed.");
        errorMessage.value = `${details.message} Nothing was saved.`;
        fieldMessages.value = listFieldErrors(details.fieldErrors, 12);
    } finally {
        isSubmitting.value = false;
    }
};
</script>

<style scoped>
.import-form {
    display: flex;
    flex-direction: column;
    gap: 1rem;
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
}

.mono,
code {
    font-family: var(--font-mono);
    font-size: 0.875rem;
}

.format-help summary {
    cursor: pointer;
    font-weight: 600;
}

.format-help p {
    color: var(--p-text-muted-color);
    font-size: 0.9375rem;
}

.format-help pre {
    max-height: 16rem;
    overflow: auto;
    padding: 0.75rem;
    border-radius: var(--p-content-border-radius);
    background: var(--p-surface-800);
    white-space: pre;
}

.sample-actions {
    display: flex;
    gap: 0.5rem;
    margin-top: 0.5rem;
}

.error-list {
    margin: 0.5rem 0 0 0;
    padding-left: 1.25rem;
}

@media (max-width: 720px) {
    .grid {
        grid-template-columns: 1fr;
    }
}
</style>
