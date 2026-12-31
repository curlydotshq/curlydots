<template>
  <section class="source-pane" aria-label="Source">
    <h4>Source · {{ languageName(benchmarkCase.source_language) }}</h4>
    <p class="text">{{ benchmarkCase.source_text }}</p>
    <div class="tags">
      <Tag :value="directionLabel(benchmarkCase.direction)" severity="secondary" />
      <Tag :value="benchmarkCase.split" :severity="benchmarkCase.split === 'test' ? 'info' : 'secondary'" />
      <Tag :value="benchmarkCase.domain" severity="secondary" />
      <Tag
        :value="benchmarkCase.formality ? `formality: ${benchmarkCase.formality}` : 'formality: not specified'"
        severity="secondary"
      />
    </div>

    <div v-if="benchmarkCase.instructions" class="block">
      <strong>Instructions</strong>
      <p class="text">{{ benchmarkCase.instructions }}</p>
    </div>
    <div v-if="benchmarkCase.context" class="block">
      <strong>Context</strong>
      <p class="text">{{ benchmarkCase.context }}</p>
    </div>
    <div v-if="benchmarkCase.code_context" class="block">
      <strong>Code context</strong>
      <pre class="code">{{ benchmarkCase.code_context }}</pre>
    </div>
    <div v-if="metadataEntries.length > 0" class="block">
      <strong>Metadata</strong>
      <dl class="metadata">
        <template v-for="[key, value] in metadataEntries" :key="key">
          <dt>{{ key }}</dt>
          <dd>{{ value }}</dd>
        </template>
      </dl>
    </div>
    <span class="muted">Added in v{{ benchmarkCase.added_in_version }} · source and context are read-only</span>
  </section>
</template>

<script setup lang="ts">
import { computed } from "vue";
import Tag from "primevue/tag";
import { directionLabel, languageName } from "../logic/format";
import type { BenchmarkCase } from "../types";

interface Props {
    benchmarkCase: BenchmarkCase;
}

const props = defineProps<Props>();

const metadataEntries = computed(() =>
    Object.entries(props.benchmarkCase.metadata ?? {}).map(([key, value]) => [key, value === null ? "—" : String(value)] as const),
);
</script>

<style scoped>
.source-pane {
    display: flex;
    flex-direction: column;
    gap: 0.6rem;
    min-width: 0;
}

h4 {
    margin: 0;
    font-size: 0.9375rem;
    font-weight: 600;
}

.text {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.tags {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
}

.block {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    font-size: 0.9375rem;
}

.code {
    margin: 0;
    padding: 0.5rem;
    border-radius: var(--p-content-border-radius);
    background: var(--p-surface-900);
    font-size: 0.875rem;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.metadata {
    display: grid;
    grid-template-columns: fit-content(40%) minmax(0, 1fr);
    gap: 0.2rem 0.75rem;
    margin: 0;
}

.metadata dt {
    color: var(--p-text-muted-color);
    overflow-wrap: anywhere;
}

.metadata dd {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.875rem;
}
</style>
