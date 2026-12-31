<template>
  <div class="user-menu">
    <button
      ref="trigger"
      class="user-menu-trigger"
      type="button"
      aria-haspopup="dialog"
      :aria-expanded="expanded"
      aria-label="User menu"
      @click="toggle"
    >
      <Avatar v-if="user.avatar" :image="user.avatar" :alt="user.name" shape="circle" class="user-avatar" />
      <Avatar v-else :label="userInitials" shape="circle" class="user-avatar user-avatar-initials" />
      <div class="user-info">
        <span class="user-name">{{ user.name }}</span>
        <span class="user-email">{{ user.email }}</span>
      </div>
      <i class="pi pi-chevron-up chevron-icon" :class="{ open: expanded }" aria-hidden="true" />
    </button>

    <Popover ref="popover" :show-close-icon="false" append-to="body" @show="onShow" @hide="onHide">
      <div ref="panel" class="user-menu-list">
        <button type="button" class="user-menu-item" @click="onSettings">
          <i class="pi pi-cog user-menu-item-icon" aria-hidden="true" />
          <span class="user-menu-item-label">Settings</span>
        </button>
        <div class="user-menu-separator" />
        <button type="button" class="user-menu-item user-menu-item-danger" @click="onLogout">
          <i class="pi pi-sign-out user-menu-item-icon" aria-hidden="true" />
          <span class="user-menu-item-label">Log out</span>
        </button>
      </div>
    </Popover>
  </div>
</template>

<script setup lang="ts">
import Avatar from "primevue/avatar"
import Popover from "primevue/popover"
import { computed, nextTick, ref } from "vue"

import type User from "../modules/auth/types"

interface Props {
  user: User
}

type Emits = (event: "settings" | "logout") => void

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

interface PopoverOverlay {
  hide: () => void
  toggle: (event: {
    currentTarget: HTMLElement
    target: HTMLElement
  }) => void
}

const popover = ref<PopoverOverlay | null>(null)
const trigger = ref<HTMLElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const expanded = ref(false)

// Get user initials for avatar fallback
const userInitials = computed(() => {
  const name = props.user.name || ""
  const parts = name.trim().split(/\s+/)
  if (parts.length >= 2) {
    const first = parts[0]?.[0] ?? ""
    const last = parts[parts.length - 1]?.[0] ?? ""
    return (first + last).toUpperCase()
  }
  return name.slice(0, 2).toUpperCase()
})

const toggle = (event?: MouseEvent) => {
  const anchor = event?.currentTarget instanceof HTMLElement ? event.currentTarget : trigger.value

  if (!anchor) {
    return
  }

  popover.value?.toggle({
    currentTarget: anchor,
    target: anchor,
  })
}

const onShow = async () => {
  expanded.value = true
  await nextTick()
  panel.value?.querySelector<HTMLElement>("button")?.focus()
}

const onHide = () => {
  const active = document.activeElement
  const insidePanel = active instanceof Node && panel.value?.contains(active)
  expanded.value = false
  if (insidePanel || active === document.body) {
    trigger.value?.focus()
  }
}

const hidePopover = () => {
  popover.value?.hide()
}

const onSettings = () => {
  hidePopover()
  emit("settings")
}

const onLogout = () => {
  hidePopover()
  emit("logout")
}
</script>

<style scoped>
.user-menu {
  width: 100%;
}

.user-menu-trigger {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  width: 100%;
  padding: 0.625rem;
  background: transparent;
  border: none;
  border-radius: var(--p-content-border-radius);
  cursor: pointer;
  text-align: left;
  transition: background-color 0.15s ease;
}

.user-menu-trigger:hover {
  background-color: var(--p-content-hover-background);
}

.user-avatar {
  flex-shrink: 0;
}

.user-avatar-initials {
  background-color: var(--p-primary-color);
  color: var(--p-primary-contrast-color);
}

.user-info {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}

.user-name {
  font-size: 0.9375rem;
  font-weight: 500;
  color: var(--p-text-color);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.user-email {
  font-size: 0.8125rem;
  color: var(--p-text-muted-color);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.chevron-icon {
  flex-shrink: 0;
  font-size: 0.8125rem;
  color: var(--p-text-muted-color);
  transition: transform 0.15s ease;
}

.chevron-icon.open {
  transform: rotate(180deg);
}

.user-menu-list {
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
  width: min(14.375rem, 75vw);
}

.user-menu-item {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  width: 100%;
  padding: 0.55rem 0.65rem;
  border: 0;
  border-radius: var(--p-content-border-radius);
  background: transparent;
  color: var(--p-text-color);
  font: inherit;
  font-size: 0.9375rem;
  font-weight: 500;
  text-align: left;
  cursor: pointer;
  transition: background-color 0.15s ease, color 0.15s ease;
}

.user-menu-item:hover {
  background: var(--p-content-hover-background);
}

.user-menu-item-icon {
  font-size: 0.9375rem;
  color: var(--p-text-muted-color);
}

.user-menu-item-danger:hover,
.user-menu-item-danger:hover .user-menu-item-icon {
  color: var(--danger);
}

.user-menu-separator {
  height: 1px;
  margin: 0.25rem 0;
  background: var(--p-content-border-color);
}
</style>
