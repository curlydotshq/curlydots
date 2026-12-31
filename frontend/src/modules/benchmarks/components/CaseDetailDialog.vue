<template>
  <Dialog
    :visible="benchmarkCase !== null"
    modal
    :header="benchmarkCase ? `Case ${benchmarkCase.external_id}` : 'Case'"
    :style="{ width: '74rem', maxWidth: '96vw' }"
    :breakpoints="{ '767px': '100vw' }"
    class="case-dialog"
    @update:visible="handleVisible"
  >
    <div v-if="benchmarkCase" class="panes">
      <CaseSourcePane class="pane" :benchmark-case="benchmarkCase" />

      <section class="pane target-pane" aria-label="Reference alternatives">
        <div class="target-header">
          <h4>Reference alternatives · {{ language }}</h4>
          <span class="muted">{{ references.length }} / {{ MAX_REFERENCES }}</span>
        </div>
        <p class="muted intro">
          References are examples, not the only valid wording. Check each alternative before marking it verified; new and
          edited alternatives stay unverified until then.
        </p>

        <CaseReferenceCard
          v-for="(reference, index) in references"
          :key="reference.id"
          :reference="reference"
          :position="index + 1"
          :language="language"
          :mode="cardMode(reference)"
          :draft="editor?.mode === 'edit' ? editor.draft : ''"
          :problem="problem"
          :is-unchanged="isUnchanged"
          :can-save="canSave"
          :can-remove="canRemoveReference(references)"
          :is-busy="busyTarget === reference.id"
          :is-locked="isLocked"
          :error="errorFor(reference.id)"
          @update:draft="setDraft"
          @edit="startEdit(reference)"
          @remove="startRemove(reference)"
          @verify="verify(reference)"
          @save="save"
          @cancel="cancel"
          @confirm-remove="confirmRemove"
        />
        <small v-if="!canRemoveReference(references)" class="muted">
          The only reference cannot be removed; edit it instead.
        </small>

        <ReferenceTextEditor
          v-if="editor?.mode === 'add'"
          input-id="reference-add-text"
          :label="`New alternative · ${language}`"
          :draft="editor.draft"
          save-label="Save alternative"
          :problem="editor.draft.trim() === '' ? null : problem"
          hint="The new alternative is saved as unverified."
          :error="errorFor(ADD_TARGET)"
          :is-busy="busyTarget === ADD_TARGET"
          :can-save="canSave"
          class="add-editor"
          @update:draft="setDraft"
          @save="save"
          @cancel="cancel"
        />
        <div v-else class="add-row">
          <Button
            label="Add alternative"
            icon="pi pi-plus"
            size="small"
            severity="secondary"
            outlined
            :disabled="isLocked || !canAddReference(references)"
            @click="startAdd"
          />
          <small v-if="!canAddReference(references)" class="muted">
            A case can have at most {{ MAX_REFERENCES }} references. Edit or remove one to add another.
          </small>
        </div>
      </section>
    </div>

    <template #footer>
      <Button label="Close" severity="secondary" @click="emit('close')" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { computed } from "vue";
import Button from "primevue/button";
import Dialog from "primevue/dialog";
import CaseReferenceCard from "./CaseReferenceCard.vue";
import CaseSourcePane from "./CaseSourcePane.vue";
import ReferenceTextEditor from "./ReferenceTextEditor.vue";
import { languageName } from "../logic/format";
import { canAddReference, canRemoveReference, MAX_REFERENCES } from "../logic/referenceEdit";
import useCaseReferenceActions from "../logic/useCaseReferenceActions";
import type { BenchmarkCase, CaseReference } from "../types";

interface Props {
    teamSlug: string;
    datasetId: string;
    benchmarkCase: BenchmarkCase | null;
}

interface Emits {
    (event: "close"): void;
    (event: "updated", benchmarkCase: BenchmarkCase, message: string): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const {
    ADD_TARGET,
    busyTarget,
    canSave,
    cancel,
    confirmRemove,
    editor,
    errorFor,
    isLocked,
    isUnchanged,
    problem,
    save,
    setDraft,
    startAdd,
    startEdit,
    startRemove,
    verify,
} = useCaseReferenceActions({
    teamSlug: () => props.teamSlug,
    datasetId: () => props.datasetId,
    benchmarkCase: () => props.benchmarkCase,
    onUpdated: (updated, message) => emit("updated", updated, message),
});

const references = computed(() => props.benchmarkCase?.references ?? []);
const language = computed(() => (props.benchmarkCase ? languageName(props.benchmarkCase.target_language) : ""));

const cardMode = (reference: CaseReference): "edit" | "remove" | null =>
    editor.value && editor.value.mode !== "add" && editor.value.referenceId === reference.id ? editor.value.mode : null;

const handleVisible = (visible: boolean): void => {
    if (!visible) {
        emit("close");
    }
};
</script>

<style scoped>
.panes {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
    gap: 1.25rem;
}

.pane {
    min-width: 0;
    max-height: min(68dvh, 52rem);
    overflow-y: auto;
    padding-right: 0.25rem;
}

.target-pane {
    display: flex;
    flex-direction: column;
    gap: 0.6rem;
}

.target-header {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.5rem;
}

.target-header h4 {
    margin: 0;
    font-size: 0.9375rem;
    font-weight: 600;
}

.intro {
    margin: 0;
}

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.875rem;
}

.add-editor {
    padding: 0.75rem;
    border: 1px dashed var(--p-primary-color);
    border-radius: var(--p-content-border-radius);
}

.add-row {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.35rem;
}

:global(.case-dialog .p-dialog-title) {
    overflow-wrap: anywhere;
}

:global(.case-dialog .p-dialog-content) {
    min-height: 0;
}

:global(.case-dialog .p-dialog-footer) {
    flex-shrink: 0;
    background: var(--p-dialog-background);
    border-top: 1px solid var(--p-content-border-color);
    padding-top: 0.75rem;
}

@media (max-width: 767px) {
    .panes {
        grid-template-columns: minmax(0, 1fr);
    }

    .pane {
        max-height: none;
        overflow: visible;
        padding-right: 0;
    }

    :global(.p-dialog.case-dialog) {
        width: 100vw !important;
        max-width: 100vw !important;
        height: 100dvh;
        max-height: 100dvh;
        margin: 0;
        border-radius: 0;
    }
}
</style>
