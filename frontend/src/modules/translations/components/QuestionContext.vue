<template>
  <details v-if="snippets.length" class="question-context">
    <summary>Show code</summary>
    <figure v-for="(item, index) in snippets" :key="index">
      <figcaption v-if="item.location">{{ item.location }}</figcaption>
      <pre v-if="item.code">{{ item.code }}</pre>
    </figure>
  </details>
</template>

<script setup lang="ts">
import { computed } from "vue"

import { contextSnippets } from "../logic/questions"

const props = defineProps<{ context: string | null }>()
const snippets = computed(() => contextSnippets(props.context))
</script>

<style scoped>
.question-context {
  font-size: 0.875rem;
}
summary {
  width: fit-content;
  padding: 0.25rem 0;
  color: var(--p-text-muted-color);
  cursor: pointer;
}
summary:hover {
  color: var(--p-text-color);
}
figure {
  margin: 0.25rem 0 0.5rem;
}
figcaption {
  color: var(--p-text-muted-color);
  overflow-wrap: anywhere;
}
pre {
  max-height: 14rem;
  margin: 0.25rem 0 0;
  padding: 0.75rem;
  overflow: auto;
  border-radius: var(--p-content-border-radius);
  background: var(--p-content-hover-background);
  font-family: var(--font-mono);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
