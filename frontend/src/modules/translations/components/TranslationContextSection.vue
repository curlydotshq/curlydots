<template>
  <section class="detail-section">
    <h4>Context</h4>
    <div v-if="hasContext && context" class="context-container">
      <pre
        class="context-block"
        :class="{ 'context-block-collapsed': showContextToggle && !isContextExpanded }"
        >{{ context }}</pre
      >
      <div v-if="showContextToggle" class="context-actions">
        <Button
          :label="isContextExpanded ? 'Collapse' : 'Expand'"
          severity="secondary"
          text
          @click="emit('toggle-expand')"
        />
      </div>
    </div>
    <p v-else class="no-data">No context available</p>
  </section>
</template>

<script setup lang="ts">
import Button from 'primevue/button'

interface Props {
  hasContext: boolean
  context: string | null
  showContextToggle: boolean
  isContextExpanded: boolean
}

type Emits = (event: 'toggle-expand') => void;

defineProps<Props>()
const emit = defineEmits<Emits>()
</script>

<style scoped>
.detail-section {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.detail-section h4 {
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  font-weight: 400;
  text-transform: uppercase;
  color: var(--p-text-muted-color);
  margin: 0;
}

.context-block {
  background: var(--p-content-background);
  font-family: var(--font-mono);
  font-size: 0.9375rem;
  padding: 1rem;
  border-radius: var(--p-content-border-radius);
  overflow-x: auto;
  white-space: pre-wrap;
  word-break: break-word;
  margin: 0;
  overflow-y: visible;
}

.context-block-collapsed {
  max-height: 200px;
  overflow-y: auto;
}

.context-actions {
  margin-top: 0.5rem;
}

.no-data {
  color: var(--p-text-muted-color);
  font-style: italic;
  margin: 0;
}
</style>
