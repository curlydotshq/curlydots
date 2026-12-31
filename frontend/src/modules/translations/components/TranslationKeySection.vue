<template>
  <section class="detail-section">
    <h4>Key</h4>
    <code class="key-code-large">{{ translationKey }}</code>
  </section>
</template>

<script setup lang="ts">
interface Props {
  translationKey: string
}

defineProps<Props>()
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

.key-code-large {
  background: var(--p-content-background);
  font-family: var(--font-mono);
  font-size: 1rem;
  padding: 0.5rem 0.75rem;
  border-radius: var(--p-content-border-radius);
  display: block;
  word-break: break-all;
}
</style>
