<template>
  <component :is="props.authenticated ? AppPage : 'section'" v-bind="wrapperProps">
    <div :class="props.authenticated ? 'not-found-body' : 'not-found-guest'">
      <span class="status-code">{{ copy.code }}</span>
      <EmptyState
        :as="props.authenticated ? 'h2' : 'h1'"
        illustration="search"
        :title="copy.title"
        :description="copy.description"
      >
        <template v-if="props.path" #details>
          <p class="requested-path">
            <code>{{ props.path }}</code>
          </p>
        </template>
        <template v-for="action in actions" :key="action.id">
          <Button
            v-if="action.to"
            as="router-link"
            :to="action.to"
            :label="action.label"
            :icon="action.icon"
            :severity="action.severity"
            :outlined="action.outlined"
          />
          <Button
            v-else
            :label="action.label"
            :icon="action.icon"
            :severity="action.severity"
            :outlined="action.outlined"
            @click="router.back()"
          />
        </template>
      </EmptyState>
    </div>
  </component>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import { computed, ref, watch } from "vue"
import { useRouter } from "vue-router"

import { hasInAppBackHistory, notFoundActions, notFoundCopy } from "../notFound"
import type { NotFoundKind } from "../notFound"
import AppPage from "./AppPage.vue"
import EmptyState from "./EmptyState.vue"

const props = withDefaults(
  defineProps<{
    kind?: NotFoundKind
    authenticated: boolean
    path?: string
    teamSlug?: string
  }>(),
  {
    kind: "page",
    path: "",
    teamSlug: undefined,
  },
)

const router = useRouter()
const canGoBack = ref(false)

watch(
  () => props.path,
  () => {
    canGoBack.value = hasInAppBackHistory()
  },
  { immediate: true },
)

const copy = computed(() => notFoundCopy(props.kind))
const wrapperProps = computed(() =>
  props.authenticated ? { title: copy.value.pageTitle } : { class: "not-found-guest-section" },
)
const actions = computed(() =>
  notFoundActions({
    kind: props.kind,
    authenticated: props.authenticated,
    teamSlug: props.teamSlug,
    canGoBack: canGoBack.value,
  }),
)
</script>

<style scoped>
.not-found-guest-section {
  width: min(36rem, 100%);
}

.not-found-body,
.not-found-guest {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 2rem var(--page-gutter);
}

.not-found-guest {
  padding: 0;
}

.status-code {
  display: inline-block;
  padding: 0.125rem 0.5rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  background: var(--p-surface-900);
  color: var(--p-text-muted-color);
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  letter-spacing: 0.04em;
}

.not-found-body :deep(.empty-state),
.not-found-guest :deep(.empty-state) {
  padding-top: 1rem;
}

.requested-path {
  margin: 0;
  text-align: center;
}

.requested-path code {
  display: inline-block;
  max-width: 100%;
  padding: 0.25rem 0.625rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  background: var(--p-surface-900);
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
  overflow-wrap: anywhere;
}
</style>
