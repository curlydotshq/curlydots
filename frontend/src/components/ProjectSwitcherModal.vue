<template>
  <Dialog
    v-model:visible="visible"
    modal
    dismissable-mask
    position="top"
    header="Switch project"
    :style="{ width: 'min(32rem, 94vw)', marginTop: '12vh' }"
  >
    <IconField>
      <InputIcon class="pi pi-search" />
      <InputText
        v-model="query"
        autofocus
        fluid
        placeholder="Search projects by name or slug"
        aria-label="Search projects"
        role="combobox"
        aria-controls="project-options"
        aria-expanded="true"
        aria-autocomplete="list"
        :aria-activedescendant="matches[highlight] ? 'project-' + highlight : undefined"
        @keydown.down.prevent="move(1)"
        @keydown.up.prevent="move(-1)"
        @keydown.home.prevent="jump(0)"
        @keydown.end.prevent="jump(matches.length - 1)"
        @keydown.enter.prevent="onEnter"
      />
    </IconField>
    <div id="project-options" ref="options" role="listbox" aria-label="Projects">
      <div
        v-for="(project, index) in matches"
        :id="'project-' + index"
        :key="project.id"
        role="option"
        :aria-selected="index === highlight"
        @mousemove="highlight = index"
        @click="select(index)"
      >
        <i class="pi pi-folder" aria-hidden="true" />
        <div class="name">
          {{ project.name }}<small>{{ project.slug }}</small>
        </div>
        <i
          class="pi pi-check check-slot"
          :class="{ inactive: project.slug !== store.currentProjectSlug }"
          aria-hidden="true"
        />
        <span v-if="project.slug === store.currentProjectSlug" class="sr-only">(current)</span>
      </div>
    </div>
    <div class="status-row" role="status">
      <template v-if="!matches.length">
        <p v-if="store.isLoading || store.error">{{ store.isLoading ? 'Loading projects…' : store.error }}</p>
        <EmptyState
          v-else
          as="div"
          compact
          :illustration="store.hasProjects ? 'search' : 'projects'"
          :title="store.hasProjects ? 'No matching projects' : 'No projects yet'"
        />
        <Button
          v-if="store.error && !store.isLoading"
          text
          size="small"
          label="Retry"
          @click="store.fetchProjects(props.teamSlug)"
        />
      </template>
    </div>
    <template #footer>
      <div class="actions">
        <Button
          text
          size="small"
          icon="pi pi-plus"
          label="Create project"
          :disabled="store.isLoading"
          @click="visible = false; emit('create')"
        />
        <Button text size="small" severity="secondary" label="View all projects" @click="viewAll" />
      </div>
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import EmptyState from "./EmptyState.vue"
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import IconField from "primevue/iconfield"
import InputIcon from "primevue/inputicon"
import InputText from "primevue/inputtext"
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"

import useProjectsStore from "../modules/projects"
import { matchingProjects, projectTarget } from "../modules/projects/logic/navigation"

const props = defineProps<{
  teamSlug: string
}>()
const visible = defineModel<boolean>("visible", {
  required: true,
})
const emit = defineEmits<{
  create: []
}>()
const store = useProjectsStore()
const route = useRoute()
const router = useRouter()
const options = ref<HTMLElement>()
const query = ref("")
const highlight = ref(0)
const matches = computed(() => matchingProjects(store.projects, query.value))

watch(visible, (open) => {
  query.value = ""
  if (!open) {
    highlight.value = 0
    return
  }
  const activeIndex = store.projects.findIndex((project) => project.slug === store.currentProjectSlug)
  highlight.value = activeIndex === -1 ? 0 : activeIndex
})
watch(matches, () => {
  if (query.value.trim()) {
    highlight.value = 0
    if (options.value) {
      options.value.scrollTop = 0
    }
  } else {
    const activeIndex = matches.value.findIndex((project) => project.slug === store.currentProjectSlug)
    highlight.value = activeIndex === -1 ? 0 : activeIndex
  }
})
const jump = (index: number) => {
  const count = matches.value.length
  if (!count) {
    return
  }
  highlight.value = Math.max(0, Math.min(index, count - 1))
  options.value?.children[highlight.value]?.scrollIntoView({
    block: "nearest",
  })
}
const move = (delta: number) => {
  const count = matches.value.length
  if (!count) {
    return
  }
  highlight.value = (highlight.value + delta + count) % count
  options.value?.children[highlight.value]?.scrollIntoView({
    block: "nearest",
  })
}
const onEnter = (event: KeyboardEvent) => {
  if (event.isComposing) {
    return
  }
  select(highlight.value)
}
const select = (index: number) => {
  const project = matches.value[index]
  if (!project) {
    return
  }
  visible.value = false
  void router.push(projectTarget(route.name, props.teamSlug, project.slug))
}
const viewAll = () => {
  visible.value = false
  void router.push({
    name: "team-projects",
    params: {
      teamSlug: props.teamSlug,
    },
  })
}
</script>

<style scoped>
[role="listbox"] {
  margin-top: 0.75rem;
  max-height: min(45vh, 22rem);
  overflow-y: auto;
}
[role="option"] {
  display: flex;
  align-items: center;
  gap: 0.875rem;
  padding: 0.75rem;
  border-radius: var(--p-content-border-radius);
  cursor: pointer;
  font-weight: 500;
}
[aria-selected="true"] {
  background: var(--p-highlight-background);
  color: var(--p-highlight-color);
}
.name {
  flex: 1;
  min-width: 0;
}
.name,
small {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
small,
p {
  display: block;
  margin-top: 0.2rem;
  color: var(--p-text-muted-color);
  font-weight: 400;
}
p {
  padding: 0.75rem;
  text-align: center;
}
.status-row {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.25rem;
}
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
}
.check-slot {
  width: 1rem;
  flex: none;
  text-align: center;
}
.check-slot.inactive {
  visibility: hidden;
}
.actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  width: 100%;
  padding-top: 0.75rem;
  border-top: 1px solid var(--p-content-border-color);
}
@media (max-width: 767px) {
  .actions :deep(.p-button) {
    min-height: 2.5rem;
  }
}
</style>
