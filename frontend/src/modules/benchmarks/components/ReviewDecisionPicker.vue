<template>
  <SelectButton
    v-model="decision"
    :options="decisionOptions"
    option-label="label"
    option-value="value"
    aria-label="Review decision"
    class="decision-picker"
  />
</template>

<script setup lang="ts">
import SelectButton from "primevue/selectbutton";
import type { Verdict } from "../types";

const decision = defineModel<Verdict | null>({ default: null });

const decisionOptions: { label: string; value: Verdict }[] = [
    { label: "Acceptable", value: "acceptable" },
    { label: "Minor", value: "minor" },
    { label: "Major", value: "major" },
    { label: "Critical", value: "critical" },
    { label: "Needs context", value: "needs_context" },
];
</script>

<style scoped>
/* On narrow screens the segmented control would shrink each option and clip its label. */
@media (max-width: 640px) {
    .decision-picker {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 0.375rem;
        width: 100%;
    }

    .decision-picker :deep(.p-togglebutton) {
        width: 100%;
        min-width: 0;
        border-width: 1px;
        border-radius: var(--p-selectbutton-border-radius, 6px);
    }

    .decision-picker :deep(.p-togglebutton:last-child) {
        grid-column: 1 / -1;
    }

    .decision-picker :deep(.p-togglebutton-label) {
        white-space: normal;
        overflow-wrap: anywhere;
    }
}
</style>
