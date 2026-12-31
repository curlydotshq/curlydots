<template>
  <Dialog
    :visible="visible"
    modal
    :header="`Add case to ${dataset.name}`"
    :style="{ width: '44rem' }"
    :breakpoints="{ '960px': '95vw' }"
    @update:visible="emit('update:visible', $event)"
  >
    <div class="case-form">
      <div class="grid">
        <div class="field">
          <label for="case-id">Case id</label>
          <InputText id="case-id" v-model="form.id" placeholder="e.g. checkout-042" :invalid="Boolean(fieldErrors.id)" />
          <small v-if="fieldErrors.id" class="error">{{ fieldErrors.id }}</small>
        </div>
        <div class="field">
          <label id="case-direction-label">Direction</label>
          <SelectButton
            v-model="direction"
            :options="['en-de', 'de-en']"
            :allow-empty="false"
            aria-labelledby="case-direction-label"
          />
        </div>
        <div class="field">
          <label id="case-split-label">Split</label>
          <SelectButton v-model="form.split" :options="['test', 'dev']" :allow-empty="false" aria-labelledby="case-split-label" />
        </div>
        <div class="field">
          <label id="case-formality-label">Formality</label>
          <SelectButton
            v-model="form.formality"
            :options="formalityOptions"
            option-label="label"
            option-value="value"
            :allow-empty="false"
            aria-labelledby="case-formality-label"
          />
        </div>
        <div class="field">
          <label for="case-domain">Domain</label>
          <InputText id="case-domain" v-model="form.domain" placeholder="ui, errors, legal…" />
        </div>
      </div>

      <div class="field">
        <label for="case-source">Source text</label>
        <Textarea id="case-source" v-model="form.source" rows="3" :invalid="Boolean(fieldErrors.source)" />
        <small v-if="fieldErrors.source" class="error">{{ fieldErrors.source }}</small>
      </div>
      <div class="field">
        <label for="case-references">Reference translations (one per line)</label>
        <Textarea id="case-references" v-model="referencesText" rows="3" :invalid="Boolean(fieldErrors.references)" />
        <small class="muted">Saved as “awaiting verification” until a reviewer marks them verified.</small>
        <small v-if="fieldErrors.references" class="error">{{ fieldErrors.references }}</small>
      </div>
      <div class="field">
        <label for="case-instructions">Instructions (optional)</label>
        <Textarea id="case-instructions" v-model="form.instructions" rows="2" />
      </div>
      <div class="field">
        <label for="case-context">Context (optional)</label>
        <Textarea id="case-context" v-model="form.context" rows="2" />
      </div>
      <div class="field">
        <label for="case-code-context">Code context (optional)</label>
        <Textarea id="case-code-context" v-model="form.code_context" rows="2" class="mono" />
      </div>

      <Message v-if="errorMessage" severity="error" :closable="false">{{ errorMessage }}</Message>
    </div>

    <template #footer>
      <Button label="Cancel" severity="secondary" text @click="emit('update:visible', false)" />
      <Button label="Add case" :loading="isSubmitting" @click="handleSubmit" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { reactive, ref, watch } from "vue";
import Button from "primevue/button";
import Dialog from "primevue/dialog";
import InputText from "primevue/inputtext";
import Message from "primevue/message";
import SelectButton from "primevue/selectbutton";
import Textarea from "primevue/textarea";
import { createCase } from "../api/benchmarks";
import { readApiError } from "../logic/apiErrors";
import type { BenchmarkDataset, Direction, Split } from "../types";

interface Props {
    visible: boolean;
    teamSlug: string;
    dataset: BenchmarkDataset;
}

interface Emits {
    (event: "update:visible", value: boolean): void;
    (event: "created"): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const formalityOptions = [
    { label: "Not specified", value: null },
    { label: "Formal", value: "formal" },
    { label: "Informal", value: "informal" },
];

const emptyForm = () => ({
    id: "",
    split: "test" as Split,
    formality: null as "formal" | "informal" | null,
    domain: "",
    source: "",
    instructions: "",
    context: "",
    code_context: "",
});

const form = reactive(emptyForm());
const direction = ref<Direction>("en-de");
const referencesText = ref("");
const isSubmitting = ref(false);
const errorMessage = ref<string | null>(null);
const fieldErrors = ref<Record<string, string>>({});

watch(
    () => props.visible,
    (visible) => {
        if (visible) {
            Object.assign(form, emptyForm());
            direction.value = "en-de";
            referencesText.value = "";
            errorMessage.value = null;
            fieldErrors.value = {};
        }
    },
);

const optional = (value: string): string | null => (value.trim() === "" ? null : value.trim());

const handleSubmit = async (): Promise<void> => {
    const [sourceLanguage, targetLanguage] = direction.value.split("-") as [string, string];
    isSubmitting.value = true;
    errorMessage.value = null;
    fieldErrors.value = {};

    try {
        await createCase(props.teamSlug, props.dataset.id, {
            id: form.id.trim(),
            source_language: sourceLanguage,
            target_language: targetLanguage,
            source: form.source,
            references: referencesText.value.split("\n").map((line) => line.trim()).filter((line) => line !== ""),
            split: form.split,
            formality: form.formality,
            domain: optional(form.domain),
            instructions: optional(form.instructions),
            context: optional(form.context),
            code_context: optional(form.code_context),
        });

        emit("created");
        emit("update:visible", false);
    } catch (error) {
        const details = await readApiError(error, "Failed to add the case.");
        errorMessage.value = details.message;
        fieldErrors.value = Object.fromEntries(
            Object.entries(details.fieldErrors).map(([field, message]) => [field.split(".")[0] ?? field, message]),
        );
    } finally {
        isSubmitting.value = false;
    }
};
</script>

<style scoped>
.case-form {
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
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

.error {
    color: var(--danger);
}

.mono {
    font-family: var(--font-mono);
    font-size: 0.875rem;
}

@media (max-width: 720px) {
    .grid {
        grid-template-columns: 1fr;
    }
}
</style>
