<template>
  <AppPage :title="title" class="settings-page">
    <slot v-if="$slots.state" name="state" />
    <template v-else>
      <div class="shell">
        <nav :aria-label="`${title} sections`">
          <button
            v-for="section in sections"
            :key="section.id"
            type="button"
            :class="{ 'danger-item': section.isDanger }"
            :aria-current="active === section.id ? 'true' : undefined"
            @click="active = section.id"
          >
            <i class="pi" :class="section.icon" aria-hidden="true" />
            {{ section.label }}
            <span
              v-if="section.status && section.status !== 'Complete'"
              class="dot"
              :class="section.status"
              role="img"
              :aria-label="section.status"
              :title="section.status"
            />
          </button>
        </nav>

        <div class="pane"><slot /></div>
      </div>
      <slot name="footer" />
    </template>
  </AppPage>
</template>

<script setup lang="ts" generic="Id extends string">
import AppPage from "./AppPage.vue"

defineProps<{
  title: string
  sections: readonly { id: Id; label: string; icon: string; status?: string; isDanger?: boolean }[]
}>()
defineSlots<{
  default?: () => unknown
  /** Replaces the sections while there is nothing to show in them. */
  state?: () => unknown
  footer?: () => unknown
}>()
const active = defineModel<Id>("section", { required: true })
</script>

<style scoped>
/* Let the rail and save bar stick to the viewport within the app layout. */
:global(.app-content:has(> .settings-page)) {
  overflow: visible;
}
.settings-page {
  display: flex;
  flex-direction: column;
  min-height: 100dvh;
}
.shell {
  display: grid;
  grid-template-columns: 16rem minmax(0, 1fr);
  flex: 1;
}
nav {
  padding: 1rem 0.75rem;
  border-right: 1px solid var(--p-content-border-color);
}
nav button {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  width: 100%;
  padding: 0.75rem 1rem;
  border: none;
  border-radius: var(--p-content-border-radius);
  background: transparent;
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
  white-space: nowrap;
  cursor: pointer;
}
nav button[aria-current] {
  background: var(--p-highlight-background);
  color: var(--p-highlight-color);
}
nav button.danger-item {
  margin-top: 0.75rem;
  color: var(--danger);
}
nav button.danger-item[aria-current] {
  background: color-mix(in srgb, var(--danger) 14%, transparent);
  color: var(--danger);
}
@media (hover: hover) {
  nav button:hover {
    background: var(--p-content-hover-background);
    color: var(--p-text-color);
  }
  nav button.danger-item:hover {
    background: color-mix(in srgb, var(--danger) 12%, transparent);
    color: var(--danger);
  }
}
.dot {
  margin-left: auto;
  width: 0.5rem;
  height: 0.5rem;
}
.Incomplete {
  background: var(--attention);
}
.Error {
  background: var(--danger);
}
.pane {
  max-width: 52rem;
  padding: 2.5rem var(--page-gutter) 4rem;
}
@media (max-width: 1080px) {
  .shell {
    grid-template-columns: minmax(0, 1fr);
    align-content: start;
  }
  nav {
    display: flex;
    padding: 0.625rem var(--page-gutter);
    border-right: 0;
    border-bottom: 1px solid var(--p-content-border-color);
    overflow-x: auto;
  }
  nav button {
    width: auto;
    gap: 0.5rem;
    padding: 0.625rem 0.875rem;
  }
  nav button.danger-item {
    margin-top: 0;
  }
  nav button .dot {
    margin-left: 0;
  }
}
@media (max-width: 767px) {
  .settings-page {
    min-height: calc(100dvh - 4rem);
  }
}
</style>
