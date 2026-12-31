<template>
  <div class="empty-state" :class="{ compact }">
    <img class="empty-state-image" :src="`/img/droid/empty-${illustration}.png`" width="480" height="480" alt="" />
    <component :is="as" class="empty-state-title">{{ title }}</component>
    <p v-if="description" class="empty-state-description">{{ description }}</p>
    <div v-if="$slots.details" class="empty-state-details"><slot name="details" /></div>
    <div v-if="$slots.default" class="empty-state-actions"><slot /></div>
  </div>
</template>

<script setup lang="ts">
withDefaults(defineProps<{
  as?: "h1" | "h2" | "h3" | "div"
  illustration: "projects" | "teams" | "activity" | "keys" | "search"
  title: string
  description?: string
  compact?: boolean
}>(), { as: "h3", description: "" })
</script>

<style scoped>
.empty-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.5rem;
  padding: 2.5rem 1rem;
  text-align: center;
  overflow-wrap: anywhere;
}
.empty-state-image { width: min(15rem, 100%); height: auto; margin-bottom: 0.5rem; }
.empty-state-title { margin: 0; font-size: 1.125rem; font-weight: 600; }
.empty-state-description { max-width: 46ch; margin: 0; color: var(--p-text-muted-color); line-height: 1.5; }
.empty-state-details { width: min(34rem, 100%); margin-top: 0.75rem; text-align: left; }
.empty-state-details:empty { display: none; }
.empty-state:has(.empty-state-details:not(:empty)) .empty-state-image { width: 9rem; }
.empty-state-actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 0.5rem; margin-top: 0.75rem; }
.compact { padding: 1.25rem 0.5rem; }
.compact .empty-state-image { width: 8rem; }
.compact .empty-state-title { font-size: 0.9375rem; font-weight: 500; }
</style>
