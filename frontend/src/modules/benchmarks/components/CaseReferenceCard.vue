<template>
  <article class="reference-card" :class="{ active: mode !== null }" :aria-label="`Alternative ${position}`">
    <ReferenceTextEditor
      v-if="mode === 'edit'"
      :input-id="`reference-edit-${reference.id}`"
      :label="`Edit alternative ${position} · ${language}`"
      :draft="draft"
      save-label="Save"
      :problem="problem"
      :hint="editHint"
      :error="error"
      :is-busy="isBusy"
      :can-save="canSave"
      @update:draft="(value) => emit('update:draft', value)"
      @save="emit('save')"
      @cancel="emit('cancel')"
    />
    <template v-else>
      <p class="text">{{ reference.text }}</p>
      <div class="meta">
        <Tag
          :value="isVerified ? 'Human-verified' : 'Unverified'"
          :severity="isVerified ? 'success' : 'warn'"
          :icon="isVerified ? 'pi pi-check' : 'pi pi-clock'"
        />
        <span class="muted">{{ provenanceLine }}</span>
      </div>

      <div v-if="mode === 'remove'" class="confirm" role="group" aria-label="Confirm removal">
        <span>Remove this alternative? The dataset version increases; existing runs keep their original references.</span>
        <div class="actions">
          <Button
            label="Confirm remove"
            size="small"
            severity="danger"
            :loading="isBusy"
            :disabled="isBusy"
            @click="emit('confirm-remove')"
          />
          <Button label="Cancel" size="small" severity="secondary" text :disabled="isBusy" @click="emit('cancel')" />
        </div>
      </div>
      <div v-else class="actions">
        <Button
          v-if="!isVerified"
          label="Mark verified"
          size="small"
          severity="secondary"
          text
          :loading="isBusy"
          :disabled="isLocked"
          @click="emit('verify')"
        />
        <Button label="Edit" size="small" severity="secondary" text :disabled="isLocked" @click="emit('edit')" />
        <Button
          label="Remove"
          size="small"
          severity="danger"
          text
          :disabled="isLocked || !canRemove"
          @click="emit('remove')"
        />
      </div>
      <Message v-if="error" severity="error" :closable="false" size="small">{{ error }}</Message>
    </template>
  </article>
</template>

<script setup lang="ts">
import { computed } from "vue";
import Button from "primevue/button";
import Message from "primevue/message";
import Tag from "primevue/tag";
import ReferenceTextEditor from "./ReferenceTextEditor.vue";
import type { CaseReference } from "../types";

interface Props {
    reference: CaseReference;
    position: number;
    language: string;
    mode: "edit" | "remove" | null;
    draft: string;
    problem: string | null;
    isUnchanged: boolean;
    canSave: boolean;
    canRemove: boolean;
    isBusy: boolean;
    isLocked: boolean;
    error: string | null;
}

interface Emits {
    (event: "update:draft", value: string): void;
    (event: "edit" | "remove" | "verify" | "save" | "cancel" | "confirm-remove"): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const isVerified = computed(() => props.reference.status === "human_verified");

const provenanceLine = computed(() => {
    const parts = [
        isVerified.value ? `Verified by ${props.reference.approved_by_name ?? "a reviewer"}` : "Awaiting human verification",
        props.reference.origin,
        `added in v${props.reference.added_in_version}`,
    ];

    if (props.reference.provenance) {
        parts.push(props.reference.provenance);
    }

    return parts.join(" · ");
});

const editHint = computed(() => {
    if (props.isUnchanged) {
        return "No changes yet.";
    }

    return isVerified.value ? "Saving a changed text removes the human verification." : null;
});
</script>

<style scoped>
.reference-card {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
    padding: 0.75rem;
    border: 1px solid var(--p-content-border-color);
    border-radius: var(--p-content-border-radius);
    min-width: 0;
}

.reference-card.active {
    border-color: var(--p-primary-color);
}

.text {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.4rem;
}

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.875rem;
    overflow-wrap: anywhere;
}

.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
}

.confirm {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
    font-size: 0.9375rem;
}
</style>
