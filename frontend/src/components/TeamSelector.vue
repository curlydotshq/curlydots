<template>
  <button
    ref="trigger"
    type="button"
    class="team-trigger"
    aria-haspopup="dialog"
    :aria-expanded="expanded"
    @click="popover?.toggle($event)"
  >
    <span class="badge">{{ initials }}</span>
    <span class="identity">
      <strong>{{ current?.name ?? 'Select a team' }}</strong>
      <small v-if="current">{{ current.role }}</small>
    </span>
    <i class="pi pi-arrow-right-arrow-left switch-icon" aria-hidden="true" />
  </button>
  <Popover ref="popover" @show="onShow" @hide="onHide">
    <div ref="panel" class="panel">
      <InputText
        v-if="store.teams.length > 5"
        v-model="query"
        autofocus
        fluid
        placeholder="Search teams"
        aria-label="Search teams"
      />
      <div v-if="store.hasTeams" class="teams">
        <button
          v-for="team in filtered"
          :key="team.slug"
          type="button"
          :aria-current="current?.slug === team.slug ? 'true' : undefined"
          @click="popover?.hide(); emit('select', team.slug)"
        >
          <span>{{ team.name }}</span
          ><small>{{ team.role }}</small>
          <i
            class="pi pi-check check-slot"
            :class="{ inactive: current?.slug !== team.slug }"
            aria-hidden="true"
          />
        </button>
        <p v-if="!filtered.length">No matching teams</p>
      </div>
      <button type="button" @click="popover?.hide(); emit('create')">
        <i class="pi pi-plus" aria-hidden="true" />Create team
      </button>
      <button type="button" @click="popover?.hide(); emit('manage')">
        <i class="pi pi-users" aria-hidden="true" />Manage teams
      </button>
    </div>
  </Popover>
</template>

<script setup lang="ts">
import InputText from "primevue/inputtext"
import Popover from "primevue/popover"
import { computed, nextTick, ref } from "vue"

import useTeamsStore from "../modules/teams"

interface PopoverInstance {
  toggle: (event: Event) => void
  hide: () => void
}

const emit = defineEmits<{
  select: [
    slug: string,
  ]
  manage: []
  create: []
}>()
const store = useTeamsStore()
const trigger = ref<HTMLButtonElement>()
const panel = ref<HTMLElement>()
const popover = ref<PopoverInstance>()
const expanded = ref(false)
const query = ref("")
const current = computed(() => store.currentTeam)
const initials = computed(() => {
  const name = current.value?.name.trim() ?? ""
  const parts = name.split(/\s+/)
  return (
    (parts.length > 1 ? name.charAt(0) + parts[parts.length - 1]?.charAt(0) : name.slice(0, 2)).toUpperCase() || "+"
  )
})
const filtered = computed(() =>
  store.teams.filter((team) => team.name.toLowerCase().includes(query.value.trim().toLowerCase())),
)
const onShow = async () => {
  expanded.value = true
  if (store.teams.length <= 5) {
    await nextTick()
    const target = panel.value?.querySelector<HTMLElement>('button[aria-current="true"], button')
    target?.focus()
  }
}
const onHide = () => {
  const active = document.activeElement
  const insidePanel = active instanceof Node && panel.value?.contains(active)
  expanded.value = false
  query.value = ""
  if (insidePanel || active === document.body) {
    trigger.value?.focus()
  }
}
</script>

<style scoped>
button {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  width: 100%;
  min-width: 0;
  border: 0;
  border-radius: var(--p-content-border-radius);
  padding: 0.375rem 0.5rem;
  background: transparent;
  color: var(--p-text-color);
  font: inherit;
  font-size: 0.9375rem;
  text-align: left;
  cursor: pointer;
}
button:hover {
  background: var(--p-content-hover-background);
}
.badge {
  display: grid;
  place-items: center;
  flex: none;
  width: 2.25rem;
  height: 2.25rem;
  background: var(--p-primary-color);
  color: var(--p-primary-contrast-color);
  border-radius: var(--p-content-border-radius);
  font-weight: 600;
}
.identity {
  line-height: 1.35;
}
.identity,
.teams span {
  flex: 1;
  min-width: 0;
}
strong,
.teams span {
  display: block;
  white-space: nowrap;
  text-overflow: ellipsis;
  overflow: hidden;
}
small,
.switch-icon {
  font-size: 0.8125rem;
  text-transform: capitalize;
  color: var(--p-text-muted-color);
}
.panel {
  width: min(14.375rem, 75vw);
}
.teams {
  max-height: 40vh;
  overflow: auto;
  padding: 0.25rem 0 0.5rem;
  margin-bottom: 0.5rem;
  border-bottom: 1px solid var(--p-content-border-color);
}
.teams small {
  padding: 0.15rem 0.4rem;
  border-radius: var(--p-content-border-radius);
  background: var(--p-content-hover-background);
}
.pi-check {
  color: var(--p-primary-color);
}
.check-slot {
  width: 1rem;
  flex: none;
  text-align: center;
}
.check-slot.inactive {
  visibility: hidden;
}
</style>
