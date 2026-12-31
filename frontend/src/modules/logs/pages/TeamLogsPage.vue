<template>
  <AppPage title="Logs" class="logs-page">
    <div class="shell">
      <nav aria-label="Log sections">
        <button
          v-for="section in rail"
          :key="section.id"
          type="button"
          :aria-current="activeSection === section.id ? 'true' : undefined"
          @click="selectSection(section.id)"
        >
          <i class="pi" :class="section.icon" aria-hidden="true" />
          {{ section.label }}
        </button>
      </nav>

      <div class="pane">
        <AiRequestsLogsSection v-if="activeSection === 'ai-requests'" :team-slug="teamSlug" />
        <GithubWebhookLogsSection v-else-if="activeSection === 'github-webhooks'" :team-slug="teamSlug" />
        <SyncRunsLogsSection v-else :team-slug="teamSlug" />
      </div>
    </div>
  </AppPage>
</template>

<script setup lang="ts">
import { computed } from "vue"
import { useRoute, useRouter } from "vue-router"

import AppPage from "../../../components/AppPage.vue"
import AiRequestsLogsSection from "../components/AiRequestsLogsSection.vue"
import GithubWebhookLogsSection from "../components/GithubWebhookLogsSection.vue"
import SyncRunsLogsSection from "../components/SyncRunsLogsSection.vue"

const rail = [
  { id: "ai-requests", label: "AI Requests", icon: "pi-sparkles" },
  { id: "github-webhooks", label: "GitHub Webhooks", icon: "pi-send" },
  { id: "sync-runs", label: "Sync & PR Runs", icon: "pi-sync" },
] as const

type LogSection = (typeof rail)[number]["id"]

const route = useRoute()
const router = useRouter()
const teamSlug = computed(() => String(route.params.teamSlug))

const activeSection = computed<LogSection>(() => {
  const param = typeof route.params.section === "string" ? route.params.section : ""
  if (param === "github-webhooks" || param === "sync-runs" || param === "ai-requests") {
    return param
  }
  return "ai-requests"
})

const selectSection = (section: LogSection): void => {
  if (section === activeSection.value) {
    return
  }
  void router.replace({
    name: "team-logs",
    params: {
      teamSlug: teamSlug.value,
      section,
    },
  })
}
</script>

<style scoped>
:global(.app-content:has(> .logs-page)) {
  overflow: visible;
}
.logs-page {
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
@media (hover: hover) {
  nav button:hover {
    background: var(--p-content-hover-background);
    color: var(--p-text-color);
  }
}
.pane {
  min-width: 0;
  padding-bottom: 3rem;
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
}
@media (max-width: 767px) {
  .logs-page {
    min-height: calc(100dvh - 4rem);
  }
}
</style>
