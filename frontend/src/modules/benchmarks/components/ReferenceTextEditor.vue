<template>
  <div ref="root" class="reference-editor">
    <label :for="inputId">{{ label }}</label>
    <Textarea
      :id="inputId"
      :model-value="draft"
      rows="3"
      auto-resize
      :maxlength="MAX_REFERENCE_LENGTH"
      :invalid="problem !== null"
      :disabled="isBusy"
      @update:model-value="(value) => emit('update:draft', value ?? '')"
    />
    <small v-if="problem" class="error">{{ problem }}</small>
    <small v-else-if="hint" class="muted">{{ hint }}</small>
    <Message v-if="error" severity="error" :closable="false" size="small">{{ error }}</Message>
    <div class="actions">
      <Button :label="saveLabel" size="small" :loading="isBusy" :disabled="isBusy || !canSave" @click="emit('save')" />
      <Button label="Cancel" size="small" severity="secondary" text :disabled="isBusy" @click="emit('cancel')" />
    </div>
  </div>
</template>

<script setup lang="ts">
import { nextTick, onMounted, ref } from "vue";
import Button from "primevue/button";
import Message from "primevue/message";
import Textarea from "primevue/textarea";
import { MAX_REFERENCE_LENGTH } from "../logic/referenceEdit";

interface Props {
    inputId: string;
    label: string;
    draft: string;
    saveLabel: string;
    problem: string | null;
    hint: string | null;
    error: string | null;
    isBusy: boolean;
    canSave: boolean;
}

interface Emits {
    (event: "update:draft", value: string): void;
    (event: "save" | "cancel"): void;
}

defineProps<Props>();
const emit = defineEmits<Emits>();

const root = ref<HTMLElement | null>(null);

onMounted(async () => {
    await nextTick();
    root.value?.querySelector("textarea")?.focus();
});
</script>

<style scoped>
.reference-editor {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
    min-width: 0;
}

.reference-editor label {
    font-size: 0.9375rem;
    font-weight: 600;
}

.reference-editor :deep(textarea) {
    width: 100%;
}

.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
}

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.9375rem;
}

.error {
    color: var(--danger);
}
</style>
