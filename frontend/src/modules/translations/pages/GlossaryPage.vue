<template>
  <AppPage title="Glossary" description="Configure how specific terms should be translated">
    <template #actions>
      <Button v-if="settings" label="Add entry" icon="pi pi-plus" @click="openDialog(null)" />
    </template>

    <EmptyState
      v-if="needsSetup"
      illustration="projects"
      as="h2"
      title="Choose the project's languages first"
      description="A glossary entry belongs to a source and a target language."
    >
      <RouterLink :to="{ name: 'project-settings', params: { teamSlug, projectSlug } }"
        >Open project settings</RouterLink
      >
    </EmptyState>
    <template v-else>
      <div class="toolbar" role="search">
        <IconField class="search">
          <InputIcon class="pi pi-search" />
          <InputText
            v-model="searchInput"
            type="search"
            placeholder="Search terms, translations or hints…"
            aria-label="Search terms, translations or hints"
          />
        </IconField>
        <Select
          v-model="targetLanguage"
          :options="targetLanguages"
          :option-label="(token: string) => languageDisplayName(token)"
          :filter="targetLanguages.length > 8"
          show-clear
          placeholder="All target languages"
          aria-label="Target language"
        />
        <Select
          v-model="origin"
          :options="origins"
          option-label="label"
          option-value="value"
          show-clear
          placeholder="All origins"
          aria-label="Origin"
        />
      </div>

      <div v-if="isPending || settingsPending" class="page-state">
        <ProgressSpinner aria-label="Loading glossary" />
      </div>
      <div v-else-if="isError || settingsFailed || !glossary" class="page-state" role="alert">
        <p>Failed to load the glossary.</p>
        <Button label="Retry" severity="secondary" icon="pi pi-refresh" @click="retry" />
      </div>
      <EmptyState
        v-else-if="glossary.data.length === 0 && isFiltered"
        illustration="search"
        as="h2"
        title="No matching entries"
        description="No glossary entry matches your search and filters."
      >
        <Button label="Clear filters" severity="secondary" @click="clearFilters" />
      </EmptyState>
      <EmptyState
        v-else-if="glossary.data.length === 0"
        illustration="keys"
        as="h2"
        title="No glossary entries yet"
        description="Entries appear here when CurlyDots translates texts that share a term. You can also add your own now."
      >
        <Button label="Add entry" icon="pi pi-plus" @click="openDialog(null)" />
      </EmptyState>
      <div v-else>
        <GlossaryTable
          :entries="glossary.data"
          :loading="isPlaceholderData"
          @edit="openDialog"
          @delete="deleting = $event"
        />
        <Paginator
          v-if="glossary.meta.last_page > 1"
          :rows="glossary.meta.per_page"
          :total-records="glossary.meta.total"
          :first="(page - 1) * glossary.meta.per_page"
          @page="(event) => (page = event.page + 1)"
        />
      </div>
    </template>

    <GlossaryEntryDialog
      v-if="settings"
      v-model:visible="dialogVisible"
      :team-slug="teamSlug"
      :project-slug="projectSlug"
      :entry="editing"
      :target-languages="targetLanguages"
      :default-language="settings.default_language"
      :target-language="targetLanguage ?? lastTargetLanguage ?? targetLanguages[0] ?? ''"
      @saved="onSaved"
    />
    <GlossaryDeleteDialog
      :entry="deleting"
      :pending="removal.isPending.value"
      @cancel="deleting = null"
      @confirm="deleting && removal.mutate(deleting)"
    />
  </AppPage>
</template>

<script setup lang="ts">
import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/vue-query"
import Button from "primevue/button"
import IconField from "primevue/iconfield"
import InputIcon from "primevue/inputicon"
import InputText from "primevue/inputtext"
import Paginator from "primevue/paginator"
import ProgressSpinner from "primevue/progressspinner"
import Select from "primevue/select"
import { useToast } from "primevue/usetoast"
import { computed, onBeforeUnmount, ref, watch } from "vue"
import { useRoute } from "vue-router"

import { isApiError } from "../../../api"
import AppPage from "../../../components/AppPage.vue"
import EmptyState from "../../../components/EmptyState.vue"
import type { GlossaryEntryData } from "../../../types/generated"
import { fetchProjectSettings } from "../../projects/api/projectSettings"
import { languageDisplayName } from "../../projects/languageTokens"
import { deleteGlossaryEntry, fetchGlossary, glossaryKey } from "../api/glossary"
import type { GlossaryDraft, GlossaryOrigin } from "../api/glossary"
import GlossaryDeleteDialog from "../components/GlossaryDeleteDialog.vue"
import GlossaryEntryDialog from "../components/GlossaryEntryDialog.vue"
import GlossaryTable from "../components/GlossaryTable.vue"

const SEARCH_DELAY_MS = 300

const origins: { label: string; value: GlossaryOrigin }[] = [
  { label: "Manual", value: "user" },
  { label: "CurlyDots", value: "generated" },
]

const route = useRoute()
const toast = useToast()
const queryClient = useQueryClient()
const teamSlug = computed(() => String(route.params.teamSlug))
const projectSlug = computed(() => String(route.params.projectSlug))

/** A link to one entry names its term and languages. */
const linked = {
  term: String(route.query.term ?? ""),
  source_language: String(route.query.source_language ?? ""),
  target_language: String(route.query.target_language ?? ""),
}
const searchInput = ref(linked.term)
const search = ref(linked.term)
const targetLanguage = ref<string | null>(linked.target_language || null)
const origin = ref<GlossaryOrigin | null>(null)
const page = ref(1)
const dialogVisible = ref(false)
const editing = ref<GlossaryEntryData | null>(null)
const deleting = ref<GlossaryEntryData | null>(null)
/** Someone who adds several entries usually adds them for one language. */
const lastTargetLanguage = ref<string | null>(null)
const isFiltered = computed(() => search.value !== "" || targetLanguage.value !== null || origin.value !== null)

let searchTimer: ReturnType<typeof setTimeout> | undefined
watch(searchInput, (value) => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    search.value = value.trim()
  }, SEARCH_DELAY_MS)
})
onBeforeUnmount(() => clearTimeout(searchTimer))
watch([search, targetLanguage, origin], () => {
  page.value = 1
})

const clearFilters = () => {
  searchInput.value = ""
  search.value = ""
  targetLanguage.value = null
  origin.value = null
}
watch([teamSlug, projectSlug], () => {
  clearFilters()
  page.value = 1
  dialogVisible.value = false
  deleting.value = null
  lastTargetLanguage.value = null
})

const isIncomplete = (error: unknown): boolean => isApiError(error) && error.response.status === 422
const {
  data: settings,
  error: settingsError,
  isPending: settingsPending,
  isError: settingsFailed,
  refetch: refetchSettings,
} = useQuery({
  queryKey: computed(() => ["projectSettings", teamSlug.value, projectSlug.value]),
  queryFn: async () => {
    const { data } = await fetchProjectSettings(teamSlug.value, projectSlug.value)
    return data
  },
  retry: (failures, error) => !isIncomplete(error) && failures < 3,
})
const needsSetup = computed(() => isIncomplete(settingsError.value))
const targetLanguages = computed(() =>
  (settings.value?.translated_languages ?? []).filter((language) => language !== settings.value?.default_language),
)

const {
  data: glossary,
  isPending,
  isError,
  isPlaceholderData,
  refetch,
} = useQuery({
  queryKey: computed(() => [
    ...glossaryKey(teamSlug.value, projectSlug.value),
    { search: search.value, target_language: targetLanguage.value, origin: origin.value, page: page.value },
  ]),
  queryFn: () =>
    fetchGlossary(teamSlug.value, projectSlug.value, {
      search: search.value,
      target_language: targetLanguage.value,
      origin: origin.value,
      page: page.value,
    }),
  placeholderData: (previous, query) =>
    query?.queryKey[1] === teamSlug.value && query.queryKey[2] === projectSlug.value
      ? keepPreviousData(previous)
      : undefined,
})
watch(glossary, (value) => {
  if (value && page.value > value.meta.last_page) {
    page.value = value.meta.last_page
  }
})

const retry = () => {
  void refetch()
  void refetchSettings()
}
const refresh = () => queryClient.invalidateQueries({ queryKey: glossaryKey(teamSlug.value, projectSlug.value) })

const openDialog = (entry: GlossaryEntryData | null) => {
  editing.value = entry
  dialogVisible.value = true
}

let hasOpenedLinked = false
watch(
  [glossary, settings],
  () => {
    if (hasOpenedLinked || !glossary.value || !settings.value) {
      return
    }
    hasOpenedLinked = true
    const entry = glossary.value.data.find(
      ({ term, source_language, target_language }) =>
        term === linked.term &&
        source_language === linked.source_language &&
        target_language === linked.target_language,
    )
    if (entry) {
      openDialog(entry)
    }
  },
  { immediate: true },
)

const onSaved = async (draft: GlossaryDraft) => {
  lastTargetLanguage.value = draft.target_language
  toast.add({ severity: "success", summary: "Glossary entry saved", detail: draft.term, life: 3500 })
  await refresh()
}

const removal = useMutation({
  mutationFn: (entry: GlossaryEntryData) => deleteGlossaryEntry(teamSlug.value, projectSlug.value, entry),
  onSuccess: (_data, entry) => {
    toast.add({ severity: "success", summary: "Glossary entry deleted", detail: entry.term, life: 3500 })
  },
  onError: (error) => {
    if (isApiError(error) && error.response.status === 404) {
      toast.add({ severity: "info", summary: "This entry was already deleted", life: 5000 })
      return
    }
    const message = isApiError(error) ? error.data?.message : undefined
    toast.add({
      severity: "error",
      summary: "Could not delete the entry",
      detail: message || "Please try again.",
      life: 8000,
    })
  },
  onSettled: async () => {
    deleting.value = null
    await refresh()
  },
})
</script>

<style scoped>
.toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.75rem;
  min-height: var(--bar-height);
  box-sizing: border-box;
  padding: 0.625rem var(--page-gutter);
  border-bottom: 1px solid var(--p-content-border-color);
}
.search {
  flex: 1 1 16rem;
  max-width: 28rem;
}
.search :deep(input) {
  width: 100%;
  line-height: inherit;
}
.toolbar :deep(.p-select) {
  flex: 0 1 13rem;
}
@media (max-width: 600px) {
  .toolbar :deep(.p-select) {
    flex: 1 1 9rem;
  }
}
</style>
