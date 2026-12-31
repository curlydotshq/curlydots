<template>
  <component :is="as" class="question-detail">
    <header>
      <RouterLink class="back" :to="{ query: {} }"><i class="pi pi-arrow-left" aria-hidden="true" />All questions</RouterLink>
      <h2>{{ title }}</h2>
      <slot name="answer" />
    </header>
    <div class="body"><slot /></div>
  </component>
</template>

<script setup lang="ts">
defineProps<{ as: "form" | "article"; title: string }>()
</script>

<style scoped>
.question-detail {
  display: flex;
  flex-direction: column;
  height: 100%;
}
header {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 1.25rem;
  padding: 1.5rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
}
.body {
  flex: 1;
  min-height: 0;
  padding: 1.5rem var(--page-gutter);
  overflow-y: auto;
}
h2 {
  margin: 0;
  font-size: 1.25rem;
  font-weight: 500;
  overflow-wrap: anywhere;
}
.back {
  display: none;
  align-items: center;
  gap: 0.5rem;
  width: fit-content;
  min-height: 2.25rem;
  margin-bottom: -0.75rem;
  color: var(--p-text-muted-color);
}
@media (max-width: 1080px) {
  .back {
    display: flex;
  }
}
/* Too little height to pin the answer above the keys */
@media (max-width: 767px), (max-height: 700px) {
  .question-detail {
    display: block;
    overflow-y: auto;
  }
}
</style>
