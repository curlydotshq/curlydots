<template>
  <section ref="group" :aria-label="title" :class="{ collapsed: !expanded }">
    <h2>
      <button v-if="collapsible" type="button" :aria-expanded="expanded" :aria-controls="id" @click="toggle">
        {{ title }} ({{ questions.meta.total }})
        <i :class="expanded ? 'pi pi-chevron-up' : 'pi pi-chevron-down'" aria-hidden="true" />
      </button>
      <template v-else>{{ title }} ({{ questions.meta.total }})</template>
    </h2>
    <div v-show="expanded" :id="id">
      <RouterLink
        v-for="question in questions.data"
        :key="question.id"
        :to="{ query: { question: question.id } }"
        :aria-current="question.id === selectedId ? 'true' : undefined"
      >
        {{ question.question }}
        <small v-if="question.answer || question.keys.length > 1">{{ question.answer ?? `${question.keys.length} keys` }}</small>
      </RouterLink>
      <Paginator
        v-if="questions.meta.last_page > 1"
        :rows="questions.meta.per_page"
        :total-records="questions.meta.total"
        :first="(questions.meta.current_page - 1) * questions.meta.per_page"
        template="PrevPageLink CurrentPageReport NextPageLink"
        @page="(event) => emit('page', event.page + 1)"
      />
    </div>
  </section>
</template>

<script setup lang="ts">
import Paginator from "primevue/paginator"
import { nextTick, ref, useId, useTemplateRef, watch } from "vue"

import type { QuestionsResponse } from "../api/questions"

const props = defineProps<{
  title: string
  questions: QuestionsResponse
  selectedId: string | undefined
  /** Starts closed, unless it holds the selected question. */
  collapsible?: boolean
}>()
const emit = defineEmits<{ page: [page: number] }>()

const id = useId()
const group = useTemplateRef<HTMLElement>("group")
const expanded = ref(!props.collapsible)
const toggle = async () => {
  expanded.value = !expanded.value
  if (expanded.value) {
    await nextTick()
    group.value?.scrollIntoView({ block: "start" })
  }
}
watch(
  () => props.questions.data.some((question) => question.id === props.selectedId),
  (holdsSelected) => {
    if (holdsSelected) {
      expanded.value = true
    }
  },
  { immediate: true },
)
</script>

<style scoped>
.collapsed {
  margin-top: -1px;
  border-block: 1px solid var(--p-content-border-color);
}
h2 {
  margin: 0;
  padding: 0.875rem var(--page-gutter);
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
  font-weight: 400;
}
h2:has(button) {
  padding: 0;
}
button {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding: 0.875rem var(--page-gutter);
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  text-align: start;
  cursor: pointer;
}
button:hover {
  background: var(--p-content-hover-background);
  color: var(--p-text-color);
}
a {
  display: block;
  padding: 0.75rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
  overflow-wrap: anywhere;
}
a:hover {
  background: var(--p-content-hover-background);
}
a[aria-current="true"] {
  background: var(--p-highlight-background);
}
a:focus-visible,
button:focus-visible {
  outline: 2px solid var(--p-primary-color);
  outline-offset: -2px;
}
small {
  display: block;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
</style>
