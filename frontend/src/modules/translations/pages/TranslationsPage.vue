<template>
  <AppPage title="Translation Keys">
    <TranslationsListView
      v-model:search-query="searchQuery"
      v-model:selected-keys="selectedKeys"
      :keys="store.keys"
      :project="store.project"
      :is-project-empty="isProjectEmpty"
      :target-languages="targetLanguages"
      :ai-paused-reason="store.aiPausedReason"
      :is-translating="translateMutation.isPending.value"
      :translate-notice="translateNotice"
      :missing-only="missingOnly"
      @toggle-missing="filter({ missing: missingOnly ? undefined : '1' })"
      :qa-filter="qaFilter"
      :qa="store.qa"
      :is-retranslating="retranslateMutation.isPending.value"
      :retranslate-notice="retranslateNotice"
      :retranslate-error="retranslateError"
      @toggle-qa="(severity) => filter({ qa: qaFilter === severity ? undefined : severity })"
      @retranslate-qa="handleRetranslateQa"
      @show-all="filter({ qa: undefined, missing: undefined })"
      :is-loading="store.isLoading"
      :error="store.error ?? null"
      :sort-order="sortOrder"
      :current-page="currentPage"
      :total-records="totalRecords"
      :rows-per-page="rowsPerPage"
      @search-input="handleSearch"
      @retry="loadTranslations()"
      @clear-search="handleClearSearch"
      @sort-change="handleTableSort"
      @open-key="(key) => replace({ key: key.id })"
      @page-change="(event) => replace({ page: event.page ? event.page + 1 : undefined })"
      @open-translate="openTranslateDialog"
      @clear-selection="selectedKeys = []"
      @dismiss-notice="dismissTranslateBanner"
    />

    <TranslateKeysDialog
      :visible="translateDialogVisible"
      :selected-count="selectedKeys.length"
      :target-languages="targetLanguages"
      :ai-paused-reason="store.aiPausedReason"
      :pending="translateMutation.isPending.value"
      :error="translateDialogError"
      @close="translateDialogVisible = false"
      @submit="handleTranslateSubmit"
    />

    <TranslationDetailModal
      :visible="Boolean(keyId)"
      :can-previous="canPrevious"
      :can-next="canNext"
      @navigate="navigate"
      :title="detailTitle"
      :is-detail-pending="isDetailPending"
      :is-detail-error="isDetailError"
      :detail-error-message="detailErrorMessage"
      :detail-data="detailData"
      :save-success="saveSuccess"
      :save-error="saveError"
      :is-saving="isSaving"
      :is-deleting="isDeleting"
      :is-dismissing="dismissMutation.isPending.value"
      :has-changes="hasChanges"
      @dismiss-finding="(finding, isDismissed) => dismissMutation.mutate({ finding, isDismissed })"
      :is-context-expanded="isContextExpanded"
      :show-context-toggle="showContextToggle"
      :draft-translations="draftTranslations"
      :original-translations="originalTranslations"
      :field-errors="fieldErrors"
      :visible-histories="visibleHistories"
      @close="replace({ key: undefined })"
      @save="handleSave"
      @request-delete="requestDeleteKey"
      @retry="detailQuery.refetch()"
      @toggle-context="isContextExpanded = !isContextExpanded"
      @update-translation-value="updateDraftTranslationValue"
      @clear-field-error="clearFieldError"
      @toggle-history="toggleHistory"
    />

    <TranslationKeyDeleteDialog
      :translation-key="deletingKey"
      :pending="isDeleting"
      @cancel="deletingKey = null"
      @confirm="confirmDeleteKey"
    />
  </AppPage>
</template>

<script setup lang="ts">
import { useMutation, useQuery, useQueryClient } from "@tanstack/vue-query"
import { useToast } from "primevue/usetoast"
import { ref, watch, computed } from "vue"
import { onBeforeRouteLeave, onBeforeRouteUpdate } from "vue-router"

import api, { isApiError } from "../../../api"
import AppPage from "../../../components/AppPage.vue"
import type { TranslationQaFindingData } from "../../../types/generated"
import useAuthStore from "../../auth/stores/auth"
import TranslateKeysDialog from "../components/TranslateKeysDialog.vue"
import TranslationDetailModal from "../components/TranslationDetailModal.vue"
import TranslationKeyDeleteDialog from "../components/TranslationKeyDeleteDialog.vue"
import TranslationsListView from "../components/TranslationsListView.vue"
import { formatTranslateSummary } from "../logic/actions"
import hasNoKeys from "../logic/hasNoKeys"
import useTranslationList from "../logic/useTranslationList"
import useTranslationsStore from "../stores/translations"
import type {
  TranslateKeysMode,
  TranslateKeysResult,
  TranslationKey,
  TranslationKeyDetail,
  TranslationKeyDetailResponse,
} from "../types"

interface TableSortEvent {
  sortField?: string | ((item: unknown) => string)
  sortOrder?: 1 | -1 | 0 | null
}

interface DraftTranslationValuePayload {
  languageCode: string
  value: string
}

interface ApiErrorResponse {
  message?: string
  errors?: Record<string, string[]>
}

const store = useTranslationsStore()
const authStore = useAuthStore()
const toast = useToast()
const {
  teamSlug,
  projectSlug,
  searchQuery,
  missingOnly,
  qaFilter,
  sortOrder,
  currentPage,
  keyId,
  selectedKey,
  canPrevious,
  canNext,
  rememberPosition,
  handleSearch,
  handleClearSearch,
  loadTranslations,
  navigate,
  replace,
  filter,
} = useTranslationList()

const isContextExpanded = ref(false)
const detailErrorMessage = ref("Failed to load translation details")
const saveError = ref<string | null>(null)
const saveSuccess = ref<string | null>(null)
const retranslateNotice = ref<string | null>(null)
const retranslateError = ref<string | null>(null)
const fieldErrors = ref<Record<string, string>>({})
const draftTranslations = ref<Record<string, string>>({})
const originalTranslations = ref<Record<string, string>>({})
const latestVersions = ref<Record<string, number>>({})
const pendingSaveLanguageCodes = ref<string[]>([])
const visibleHistories = ref<Record<string, boolean>>({})
const selectedKeys = ref<TranslationKey[]>([])
const translateDialogVisible = ref(false)
const translateDialogError = ref<string | null>(null)
const translateNotice = ref<string | null>(null)
const deletingKey = ref<{ id: string; key: string } | null>(null)
const bypassDiscardGuard = ref(false)

const queryClient = useQueryClient()

const targetLanguages = computed(() =>
  (store.project?.target_languages ?? []).filter((language) => language !== store.project?.default_language),
)

const detailQueryKey = computed(() => ["translationKeyDetail", teamSlug.value, projectSlug.value, keyId.value])

const detailQuery = useQuery({
  queryKey: detailQueryKey,
  enabled: () => Boolean(keyId.value),
  retry: 2,
  queryFn: async (): Promise<TranslationKeyDetailResponse> => {
    if (!keyId.value) {
      throw new Error("Missing translation key id")
    }

    const url = `api/teams/${teamSlug.value}/projects/${projectSlug.value}/translations/${encodeURIComponent(keyId.value)}`
    try {
      return await api.get(url).json<TranslationKeyDetailResponse>()
    } catch (error) {
      detailErrorMessage.value = await extractApiErrorMessage(error, "Failed to load translation details")
      throw error
    }
  },
})

const isDetailPending = computed(() => detailQuery.isPending.value)
const isDetailError = computed(() => detailQuery.isError.value)

const detailData = computed<TranslationKeyDetail | null>(() => detailQuery.data.value?.data ?? null)

const showContextToggle = computed(() => {
  if (!detailData.value?.context) {
    return false
  }

  return detailData.value.context.length > 200
})

const detailTitle = computed(() => detailData.value?.key ?? selectedKey.value?.key ?? "Translation Key Details")

const extractApiErrorMessage = async (error: unknown, fallback: string): Promise<string> => {
  if (isApiError(error) && error.data?.message) {
    return error.data.message
  }

  if (!error || typeof error !== "object" || !("response" in error)) {
    return fallback
  }

  const { response } = error as { response: Response }

  try {
    const data = (await response.clone().json()) as ApiErrorResponse
    return data.message || fallback
  } catch {
    return fallback
  }
}

const applyDetailToForm = (detail: TranslationKeyDetail): void => {
  const originals: Record<string, string> = {}
  const versions: Record<string, number> = {}

  for (const translation of detail.translations) {
    originals[translation.language_code] = translation.value
    versions[translation.language_code] = translation.latest_version
  }

  originalTranslations.value = originals
  latestVersions.value = versions
  draftTranslations.value = { ...originalTranslations.value }
}

watch(
  () => detailData.value,
  (newDetail) => {
    if (!newDetail || hasChanges.value) {
      return
    }

    detailErrorMessage.value = "Failed to load translation details"
    applyDetailToForm(newDetail)
  },
)

const hasChanges = computed(() => {
  for (const [languageCode, value] of Object.entries(draftTranslations.value)) {
    if ((originalTranslations.value[languageCode] ?? "") !== value) {
      return true
    }
  }

  return false
})

const clearFieldError = (languageCode: string): void => {
  if (!fieldErrors.value[languageCode]) {
    return
  }

  const next = { ...fieldErrors.value }
  delete next[languageCode]
  fieldErrors.value = next
}

const toggleHistory = (languageCode: string): void => {
  visibleHistories.value = {
    ...visibleHistories.value,
    [languageCode]: !visibleHistories.value[languageCode],
  }
}

const updateDraftTranslationValue = ({ languageCode, value }: DraftTranslationValuePayload): void => {
  draftTranslations.value = {
    ...draftTranslations.value,
    [languageCode]: value,
  }
}

const updateMutation = useMutation({
  mutationFn: async (payload: {
    translations: { language_code: string; value: string; expected_version: number }[]
  }) => {
    if (!keyId.value) {
      throw new Error("Missing translation key id")
    }

    const url = `api/teams/${teamSlug.value}/projects/${projectSlug.value}/translations/${encodeURIComponent(keyId.value)}/values`
    return api.post(url, { json: payload }).json<TranslationKeyDetailResponse>()
  },
  onSuccess: (response) => {
    queryClient.setQueryData(detailQueryKey.value, response)
    applyDetailToForm(response.data)
    saveError.value = null
    fieldErrors.value = {}
    saveSuccess.value = "Saved"
    setTimeout(() => {
      saveSuccess.value = null
    }, 1500)

    rememberPosition()
    void loadTranslations()
  },
  onError: (error: unknown) => {
    saveSuccess.value = null
    saveError.value = "Failed to save changes"
    fieldErrors.value = {}

    if (!isApiError(error) || !error.data) {
      return
    }

    const { response, data } = error
    if (data.message) {
      saveError.value = data.message
    }

    if (response.status === 422 && data.errors) {
      const nextFieldErrors: Record<string, string> = {}

      for (const [key, messages] of Object.entries(data.errors)) {
        const match = key.match(/^translations\.(?<index>\d+)\.(?:language_code|value|expected_version|reasoning)$/)
        if (!match) {
          continue
        }

        const index = Number(match.groups?.index)
        const languageCode = pendingSaveLanguageCodes.value[index]
        if (!languageCode) {
          continue
        }

        nextFieldErrors[languageCode] = messages[0] ?? "Invalid value"
      }

      fieldErrors.value = nextFieldErrors
      if (Object.keys(nextFieldErrors).length > 0) {
        saveError.value = null
      }
    }
  },
})

const dismissMutation = useMutation({
  mutationFn: async ({ finding, isDismissed }: { finding: TranslationQaFindingData; isDismissed: boolean }) => ({
    queryKey: detailQueryKey.value,
    response: await api
      .patch(`api/teams/${teamSlug.value}/projects/${projectSlug.value}/qa-findings/${finding.id}`, {
        json: {
          is_dismissed: isDismissed,
          source_version: finding.source_version,
          target_version: finding.target_version,
        },
      })
      .json<TranslationKeyDetailResponse>(),
  }),
  onSuccess: ({ queryKey, response }) => {
    queryClient.setQueryData(queryKey, response)
    saveError.value = null
    rememberPosition()
    void loadTranslations()
  },
  onError: async (error: unknown) => {
    saveError.value = await extractApiErrorMessage(error, "Failed to update the finding")
  },
})

const retranslateMutation = useMutation({
  mutationFn: async (payload: { severity: string; search?: string; missing_only?: boolean }) =>
    api
      .post(`api/teams/${teamSlug.value}/projects/${projectSlug.value}/qa-findings/retranslate`, {
        json: payload,
      })
      .json<{ data: { queued_translations: number; queued_keys: number; languages: string[] } }>(),
  onSuccess: ({ data }) => {
    retranslateError.value = null
    retranslateNotice.value =
      data.queued_translations > 0
        ? `Queued ${data.queued_translations} flagged ${data.queued_translations === 1 ? "translation" : "translations"} for retranslation.`
        : "No flagged translations were queued for retranslation."
    void loadTranslations()
  },
  onError: async (error: unknown) => {
    retranslateNotice.value = null
    retranslateError.value = await extractApiErrorMessage(error, "Failed to queue retranslation")
  },
})

const handleRetranslateQa = (): void => {
  if (!qaFilter.value || totalRecords.value === 0) {
    return
  }

  const label = qaFilter.value === "error" ? "errors" : "warnings"
  if (!globalThis.confirm(`Retranslate all translations with ${label}? This will replace the flagged translations${authStore.user?.billing_enabled ? " using AI credits" : ""}.`)) {
    return
  }

  retranslateNotice.value = null
  retranslateError.value = null
  retranslateMutation.mutate({
    severity: qaFilter.value,
    ...(searchQuery.value.trim() ? { search: searchQuery.value.trim() } : {}),
    ...(missingOnly.value ? { missing_only: true } : {}),
  })
}

const isSaving = computed(() => updateMutation.isPending.value)
const isDeleting = computed(() => deleteMutation.isPending.value)

const translateMutation = useMutation({
  mutationFn: async (payload: { key_ids: string[]; languages?: string[]; mode: TranslateKeysMode }) =>
    api
      .post(`api/teams/${teamSlug.value}/projects/${projectSlug.value}/translations/translate`, {
        json: payload,
      })
      .json<{ data: TranslateKeysResult }>(),
  onSuccess: ({ data }) => {
    translateDialogVisible.value = false
    translateDialogError.value = null
    translateNotice.value = formatTranslateSummary(data)
    selectedKeys.value = []
    void loadTranslations()
  },
  onError: async (error: unknown) => {
    const message = await extractApiErrorMessage(error, "Failed to queue translations")
    translateDialogError.value = message
    translateNotice.value = null

    if (isApiError(error) && error.response.status === 409 && typeof error.data?.reason === "string") {
      store.aiPausedReason = error.data.reason
    } else if (isApiError(error) && error.response.status === 422) {
      void loadTranslations()
    }
  },
})

const closeDeletedKeyModal = async (deletedId: string): Promise<void> => {
  const cacheKey = ["translationKeyDetail", teamSlug.value, projectSlug.value, deletedId]
  deletingKey.value = null
  selectedKeys.value = selectedKeys.value.filter((item) => item.id !== deletedId)
  draftTranslations.value = {}
  originalTranslations.value = {}
  queryClient.removeQueries({ queryKey: cacheKey })
  bypassDiscardGuard.value = true
  try {
    await replace({ key: undefined })
  } finally {
    bypassDiscardGuard.value = false
  }
  void loadTranslations()
}

const deleteMutation = useMutation({
  mutationFn: async (target: { id: string; key: string }) => {
    await api.delete(
      `api/teams/${teamSlug.value}/projects/${projectSlug.value}/translations/${encodeURIComponent(target.id)}`,
    )
    return target
  },
  onSuccess: async (target) => {
    toast.add({ severity: "success", summary: "Translation key deleted", detail: target.key, life: 3500 })
    await closeDeletedKeyModal(target.id)
  },
  onError: async (error: unknown, target) => {
    if (isApiError(error) && error.response.status === 404) {
      toast.add({ severity: "info", summary: "This key was already deleted", life: 5000 })
      await closeDeletedKeyModal(target.id)
      return
    }
    deletingKey.value = null
    saveError.value = await extractApiErrorMessage(error, "Failed to delete translation key")
  },
})

const openTranslateDialog = (): void => {
  if (selectedKeys.value.length === 0) {
    return
  }
  translateDialogError.value = null
  translateDialogVisible.value = true
}

const handleTranslateSubmit = (payload: { mode: TranslateKeysMode; languages: string[] | undefined }): void => {
  if (selectedKeys.value.length === 0) {
    return
  }

  translateDialogError.value = null
  translateMutation.mutate({
    key_ids: selectedKeys.value.map((key) => key.id),
    mode: payload.mode,
    ...(payload.languages ? { languages: payload.languages } : {}),
  })
}

const dismissTranslateBanner = (): void => {
  translateNotice.value = null
}

const requestDeleteKey = (): void => {
  if (!detailData.value || isSaving.value || isDeleting.value) {
    return
  }
  deletingKey.value = { id: detailData.value.id, key: detailData.value.key }
}

const confirmDeleteKey = (): void => {
  if (!deletingKey.value || isDeleting.value) {
    return
  }
  saveError.value = null
  deleteMutation.mutate(deletingKey.value)
}

const canDiscard = () =>
  bypassDiscardGuard.value ||
  (!isSaving.value && !isDeleting.value && (!hasChanges.value || globalThis.confirm("Discard unsaved translation changes?")))
onBeforeRouteLeave(canDiscard)
onBeforeRouteUpdate((to, from) => {
  if (to.path !== from.path || to.query.key !== from.query.key) {
    return canDiscard()
  }
  return true
})

// From the last response, so the setup steps stay in place while a refetch runs.
const isProjectEmpty = computed(() => hasNoKeys(store.meta, store.filters))
const totalRecords = computed(() => store.meta?.total ?? 0)
const rowsPerPage = computed(() => store.meta?.per_page ?? 15)

const handleTableSort = (event: TableSortEvent): void => {
  if (event.sortField === "key") {
    void filter({ sort: event.sortOrder === -1 ? "key_desc" : undefined })
  }
}

watch(
  [teamSlug, projectSlug, qaFilter],
  () => {
    retranslateNotice.value = null
    retranslateError.value = null
  },
)

watch(
  [teamSlug, projectSlug, currentPage, missingOnly, qaFilter, sortOrder, searchQuery],
  () => {
    selectedKeys.value = []
    translateDialogVisible.value = false
    translateDialogError.value = null
  },
)

watch(
  [teamSlug, projectSlug],
  () => {
    translateDialogVisible.value = false
    translateDialogError.value = null
    translateNotice.value = null
    deletingKey.value = null
  },
)

watch(
  () => store.keys,
  (nextKeys) => {
    if (selectedKeys.value.length === 0) {
      return
    }
    const visibleIds = new Set(nextKeys.map((item) => item.id))
    selectedKeys.value = selectedKeys.value.filter((item) => visibleIds.has(item.id))
  },
)

watch(
  [teamSlug, projectSlug, keyId],
  () => {
    isContextExpanded.value = false
    detailErrorMessage.value = "Failed to load translation details"
    saveError.value = null
    saveSuccess.value = null
    fieldErrors.value = {}
    draftTranslations.value = {}
    originalTranslations.value = {}
    latestVersions.value = {}
    pendingSaveLanguageCodes.value = []
    visibleHistories.value = {}
    deletingKey.value = null
  },
  { flush: "sync" },
)

const handleSave = () => {
  if (!keyId.value) {
    return
  }

  const changes = Object.entries(draftTranslations.value)
    .filter(([languageCode, value]) => (originalTranslations.value[languageCode] ?? "") !== value)
    .map(([languageCode, value]) => ({
      language_code: languageCode,
      value,
      expected_version: latestVersions.value[languageCode] ?? 0,
    }))

  if (changes.length === 0) {
    return
  }

  pendingSaveLanguageCodes.value = changes.map((change) => change.language_code)
  saveError.value = null
  saveSuccess.value = null
  fieldErrors.value = {}
  updateMutation.mutate({ translations: changes })
}
</script>
