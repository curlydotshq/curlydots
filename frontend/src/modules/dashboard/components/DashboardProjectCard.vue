<template>
  <article class="project">
    <header>
      <div>
        <small>{{ project.team_name }}</small>
        <h3>
          <router-link :to="actionRoute" class="card-link">{{ project.project_name }}</router-link>
        </h3>
      </div>
      <span v-if="project.is_translating" class="status">
        <i class="pi pi-sync" aria-hidden="true" /> Translating {{ activeLabels }}
      </span>
      <span v-else-if="project.is_starting" class="status"><i class="pi pi-sync" aria-hidden="true" /> Starting translation</span>
      <span v-else-if="incomplete" class="status" :class="{ attention: !blockedMessage }">{{ project.missing_translations.toLocaleString() }} missing</span>
      <span v-else-if="!needsSetup && project.total_keys" class="status">
        <i class="pi pi-check" aria-hidden="true" /> All translated
      </span>
    </header>
    <p v-if="links.length" class="qa">
      <router-link
        v-for="link in links"
        :key="link.severity"
        :to="link.to"
        :class="link.severity"
        :aria-label="`Review ${link.label} in the translations of ${project.project_name}`"
      >
        <i :class="link.severity === 'error' ? 'pi pi-times-circle' : 'pi pi-exclamation-triangle'" aria-hidden="true" />
        {{ link.label }}
      </router-link>
      <span>in translations</span>
    </p>
    <div
      v-for="row in progress"
      :key="row.language"
      class="coverage"
    >
      <div class="metrics">
        <span>{{ row.label }}</span>
        <small
          >{{ row.translated_keys.toLocaleString() }} / {{ row.total_keys.toLocaleString() }} keys ·
          {{ row.percent }}%</small
        >
      </div>
      <progress :value="row.translated_keys" :max="row.total_keys || 1" :aria-label="row.label" />
    </div>
    <p v-if="blockedMessage" class="blocked" role="status">{{ blockedMessage }}</p>
    <footer>
      <small v-if="progress.length">{{ ready ? `Ready · ${ready}` : "No languages ready yet" }}</small>
      <small v-else-if="needsSetup">Setup incomplete</small>
      <small v-else-if="!project.total_keys">No translation keys yet</small>
      <small v-else>
        {{ project.total_keys.toLocaleString() }} {{ project.total_keys === 1 ? "key" : "keys" }} across
        {{ [project.default_language, ...project.translated_languages].map(label).join(", ") }}
      </small>
      <span v-if="action" class="action">{{ action }} →</span>
    </footer>
  </article>
</template>

<script setup lang="ts">
import { computed } from "vue"
import { languageDisplayName } from "../../projects/languageTokens"
import { blockedTranslationMessage, projectRoute, qaLinks } from "../logic/status"
import type { DashboardProjectStatus } from "../types"

const props = defineProps<{ project: DashboardProjectStatus }>()
const label = (language: string): string => {
  try {
    return languageDisplayName(language)
  } catch {
    return "Unknown language"
  }
}
const links = computed(() => qaLinks(props.project))
const incomplete = computed(() => props.project.missing_translations > 0)
const blockedMessage = computed(() => incomplete.value ? blockedTranslationMessage(props.project.ai_translation_blocked_reason) : null)
const needsSetup = computed(() => props.project.needs_setup_issues.length > 0)
const activeLabels = computed(() => props.project.languages.filter((row) => row.is_translating).map((row) => label(row.language)).join(", "))
const progress = computed(() => props.project.languages
  .filter((row) => row.is_translating || row.missing_keys > 0)
  .map((row) => ({
    language: row.language,
    is_translating: row.is_translating,
    translated_keys: row.translated_keys,
    total_keys: row.total_keys,
    label: label(row.language),
    percent: row.total_keys ? Math.floor((100 * row.translated_keys) / row.total_keys) : 0,
  })))
const ready = computed(() => props.project.languages
  .filter((row) => !row.is_translating && !row.missing_keys && row.total_keys)
  .map((row) => label(row.language)).join(", "))
const settingsLink = computed(() => needsSetup.value && !progress.value.length)
const isWorking = computed(() => props.project.is_translating || props.project.is_starting)
const reviewMissing = computed(() => incomplete.value && !isWorking.value)
const actionRoute = computed(() => reviewMissing.value
  ? { ...projectRoute(props.project, "translations"), query: { missing: "1" } }
  : projectRoute(props.project, settingsLink.value ? "settings" : "translations"))
const action = computed(() => {
  if (isWorking.value) {
    return null
  }
  if (incomplete.value) {
    return "Review missing"
  }
  if (settingsLink.value) {
    return "Open settings"
  }
  return null
})
</script>

<style scoped>
.project {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
  padding: 1.75rem var(--page-gutter);
  background: var(--p-content-background);
  overflow-wrap: anywhere;
  cursor: pointer;
}
.project:hover {
  background: var(--p-content-hover-background);
}
.project:has(.card-link:focus-visible) {
  outline: 2px solid var(--p-primary-color);
  outline-offset: -2px;
}
.card-link {
  font-weight: inherit;
}
.card-link:focus-visible {
  outline: none;
}
.card-link::after {
  content: "";
  position: absolute;
  inset: 0;
}
header,
footer,
.metrics {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 0.5rem 1rem;
}
h3 {
  margin: 0.125rem 0 0;
  font-size: 1.125rem;
  font-weight: 500;
}
small {
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
}
.status {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  color: var(--p-text-muted-color);
  font-family: var(--font-mono);
  font-size: 0.875rem;
}
.status i {
  font-size: 0.8125rem;
}
.attention {
  color: var(--attention);
}
.metrics small {
  font-family: var(--font-mono);
  font-size: 0.875rem;
}
progress {
  display: block;
  appearance: none;
  width: 100%;
  height: 4px;
  margin-top: 0.75rem;
  border: none;
  background: var(--p-surface-700);
}
progress::-webkit-progress-bar {
  background: transparent;
}
progress::-webkit-progress-value {
  background: var(--p-surface-200);
}
progress::-moz-progress-bar {
  background: var(--p-surface-200);
}
.blocked {
  margin: 0;
  color: var(--p-text-muted-color);
}
.qa {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 0.25rem 1rem;
  margin: 0;
  color: var(--p-text-muted-color);
}
.qa a {
  position: relative;
  z-index: 1;
  display: inline-flex;
  align-items: baseline;
  gap: 0.5rem;
  font-weight: 500;
}
.qa a:hover {
  text-decoration: underline;
  text-underline-offset: 0.25em;
}
.qa .error {
  color: var(--danger);
}
.qa .warning {
  color: var(--attention);
}
.qa i {
  font-size: 0.875rem;
}
footer {
  margin-top: auto;
}
footer small {
  flex: 1 1 10rem;
}
.action {
  font-weight: 500;
}
@media (max-width: 768px) {
  .qa a {
    padding: 0.875rem 0;
  }
}
</style>
