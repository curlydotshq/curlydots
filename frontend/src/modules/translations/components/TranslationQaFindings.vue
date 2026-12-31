<template>
  <section class="findings" :aria-label="`Checks for ${languageName}`">
    <ul v-if="open.length">
      <li v-for="finding in open" :key="finding.id" :class="finding.severity">
        <i
          :class="finding.severity === 'error' ? 'pi pi-times-circle' : 'pi pi-exclamation-triangle'"
          aria-hidden="true"
        />
        <div>
          <strong>{{ finding.severity === "error" ? "Error" : "Warning" }}</strong>
          <p :id="`finding-${finding.id}`">{{ finding.message }}</p>
          <small v-if="finding.confidence !== 'high'"
            >This may be intended. Dismiss it if the translation is right.</small
          >
          <small v-if="finding.was_correction_attempted"
            >CurlyDots tried to correct this automatically, but the model wasn't sure how to resolve this.</small
          >
          <GlossaryEntryPopover v-if="finding.glossary_entry" :entry="finding.glossary_entry" />
        </div>
        <Button
          label="Dismiss"
          :aria-label="`Dismiss: ${finding.message}`"
          severity="secondary"
          size="small"
          text
          :disabled="isBusy"
          @click="emit('dismiss', finding, true)"
        />
      </li>
    </ul>
    <small v-if="open.length && isDirty" class="hint">Your changes are checked when you save.</small>

    <details v-if="dismissed.length">
      <summary>{{ dismissed.length }} dismissed</summary>
      <ul>
        <li v-for="finding in dismissed" :key="finding.id">
          <i class="pi pi-eye-slash" aria-hidden="true" />
          <p>{{ finding.message }}</p>
          <Button
            label="Restore"
            :aria-label="`Restore: ${finding.message}`"
            severity="secondary"
            size="small"
            text
            :disabled="isBusy"
            @click="emit('dismiss', finding, false)"
          />
        </li>
      </ul>
      <small class="hint">A dismissed finding comes back when the source text or this translation changes.</small>
    </details>
  </section>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import { computed } from "vue"

import type { TranslationQaFindingData } from "../../../types/generated"
import GlossaryEntryPopover from "./GlossaryEntryPopover.vue"

const props = defineProps<{
  findings: TranslationQaFindingData[]
  languageName: string
  isDirty: boolean
  isBusy: boolean
}>()
const emit = defineEmits<(event: "dismiss", finding: TranslationQaFindingData, isDismissed: boolean) => void>()

const open = computed(() => props.findings.filter((finding) => !finding.is_dismissed))
const dismissed = computed(() => props.findings.filter((finding) => finding.is_dismissed))
</script>

<style scoped>
.findings {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin-top: 0.5rem;
}
ul {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin: 0;
  padding: 0;
  list-style: none;
}
li {
  display: flex;
  align-items: flex-start;
  gap: 0.625rem;
  padding: 0.625rem 0.75rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
}
li > i {
  margin-top: 0.25rem;
  font-size: 0.875rem;
}
li > div,
li > p {
  flex: 1;
  min-width: 0;
}
p {
  margin: 0;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}
.error {
  border-color: color-mix(in srgb, var(--danger) 45%, transparent);
}
.error i,
.error strong {
  color: var(--danger);
}
.warning {
  border-color: color-mix(in srgb, var(--attention) 45%, transparent);
}
.warning i,
.warning strong {
  color: var(--attention);
}
strong {
  font-size: 0.875rem;
  font-weight: 500;
}
small {
  display: block;
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
}
summary {
  width: fit-content;
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
  cursor: pointer;
}
details ul {
  margin: 0.5rem 0;
}
details li {
  color: var(--p-text-muted-color);
}
</style>
