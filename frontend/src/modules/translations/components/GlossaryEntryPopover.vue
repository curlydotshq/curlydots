<template>
  <button
    ref="trigger"
    type="button"
    class="trigger"
    aria-haspopup="dialog"
    :aria-expanded="expanded"
    @click="popover?.toggle($event)"
  >
    Show glossary entry
  </button>
  <Popover
    ref="popover"
    :close-on-escape="false"
    :aria-label="`Glossary entry ${entry.term}`"
    @show="onShow"
    @hide="onHide"
  >
    <div class="entry">
      <div class="columns">
        <div>
          <small><LanguageTokenLabel :token="entry.source_language" /></small>
          <span dir="auto">{{ entry.term }}</span>
        </div>
        <div>
          <small><LanguageTokenLabel :token="entry.target_language" /></small>
          <ul>
            <li v-for="sense in entry.senses" :key="sense.translation">
              <span dir="auto">{{ sense.translation }}</span>
              <small v-if="sense.meaning" dir="auto">{{ sense.meaning }}</small>
            </li>
          </ul>
        </div>
      </div>
      <small>Origin: {{ entry.origin === "user" ? "Manual" : "CurlyDots" }}</small>
      <!-- A new tab keeps unsaved translations. -->
      <RouterLink :to="link" target="_blank" autofocus>
        Open glossary entry <i class="pi pi-external-link" role="img" aria-label="(opens in a new tab)" />
      </RouterLink>
    </div>
  </Popover>
</template>

<script setup lang="ts">
import Popover from "primevue/popover"
import { computed, onBeforeUnmount, ref } from "vue"
import { useRoute } from "vue-router"

import LanguageTokenLabel from "../../../components/LanguageTokenLabel.vue"
import type { GlossaryEntryData } from "../../../types/generated"

const props = defineProps<{ entry: GlossaryEntryData }>()

const route = useRoute()
const trigger = ref<HTMLButtonElement>()
const popover = ref<{ toggle: (event: Event) => void; hide: () => void }>()
const expanded = ref(false)

/** Escape closes the popover only, not the dialog it was opened from. */
const onKeydown = (event: KeyboardEvent) => {
  if (event.key === "Escape") {
    event.stopPropagation()
    popover.value?.hide()
    trigger.value?.focus()
  }
}
const onShow = () => {
  expanded.value = true
  globalThis.addEventListener("keydown", onKeydown, { capture: true })
}
const onHide = () => {
  expanded.value = false
  globalThis.removeEventListener("keydown", onKeydown, { capture: true })
}
onBeforeUnmount(onHide)

const link = computed(() => ({
  name: "project-glossary",
  params: { teamSlug: route.params.teamSlug, projectSlug: route.params.projectSlug },
  query: {
    term: props.entry.term,
    source_language: props.entry.source_language,
    target_language: props.entry.target_language,
  },
}))
</script>

<style scoped>
.trigger {
  margin-top: 0.25rem;
  padding: 0;
  border: 0;
  background: none;
  color: var(--p-primary-color);
  font: inherit;
  font-size: 0.8125rem;
  text-decoration: underline;
  cursor: pointer;
}
.entry {
  display: grid;
  gap: 0.75rem;
  width: min(26rem, 80vw);
  overflow-wrap: anywhere;
}
.columns {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.columns > :first-child {
  padding-inline-end: 1rem;
}
.columns > :last-child {
  padding-inline-start: 1rem;
  border-inline-start: 1px solid var(--p-content-border-color);
}
ul {
  display: grid;
  gap: 0.5rem;
  max-height: 40vh;
  margin: 0;
  padding: 0;
  overflow: auto;
  list-style: none;
}
small {
  display: block;
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
}
a {
  width: fit-content;
  color: var(--p-primary-color);
  font-size: 0.875rem;
}
.pi-external-link {
  font-size: 0.75rem;
}
</style>
