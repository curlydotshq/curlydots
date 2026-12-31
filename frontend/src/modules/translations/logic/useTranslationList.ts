import { computed, onUnmounted, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import useTranslationsStore from "../stores/translations"
import { qaSeverity } from "./qa"
import type { LocationQueryRaw } from "vue-router"

const useTranslationList = () => {
  const route = useRoute()
  const router = useRouter()
  const store = useTranslationsStore()
  const teamSlug = computed(() => String(route.params.teamSlug))
  const projectSlug = computed(() => String(route.params.projectSlug))
  const query = computed(() => typeof route.query.q === "string" ? route.query.q : "")
  const searchQuery = ref(query.value)
  const missingOnly = computed(() => route.query.missing === "1")
  const qaFilter = computed(() => qaSeverity(route.query.qa))
  const sortOrder = computed(() => route.query.sort === "key_desc" ? "key_desc" : "key_asc")
  const currentPage = computed(() => {
    const page = Number(route.query.page)
    return Number.isSafeInteger(page) && page > 0 ? page : 1
  })
  const keyId = computed(() => typeof route.query.key === "string" ? route.query.key : "")
  const index = computed(() => store.keys.findIndex((key) => key.id === keyId.value))
  const selectedKey = computed(() => store.keys[index.value])
  // Saving the last missing value removes this row from the filtered list.
  const savedPosition = ref<number>()
  watch([teamSlug, projectSlug, keyId], () => {
    savedPosition.value = undefined
  })
  const rememberPosition = () => {
    if (index.value >= 0) {
      savedPosition.value = index.value
    }
  }
  const position = computed(() => index.value >= 0 ? index.value : savedPosition.value)
  const nextIndex = computed(() => index.value >= 0 ? index.value + 1 : savedPosition.value)
  const canPrevious = computed(() => !store.isLoading && position.value !== undefined &&
    (position.value > 0 || currentPage.value > 1))
  const canNext = computed(() => !store.isLoading && nextIndex.value !== undefined &&
    (nextIndex.value < store.keys.length || currentPage.value < (store.meta?.last_page ?? 1)))

  let timer: ReturnType<typeof setTimeout> | undefined
  const cancelSearch = () => clearTimeout(timer)
  onUnmounted(cancelSearch)

  const replace = (changes: LocationQueryRaw) => {
    cancelSearch()
    if (!("q" in changes)) {
      searchQuery.value = query.value
    }
    return router.replace({ query: { ...route.query, ...changes } })
  }
  const filter = (changes: LocationQueryRaw = {}) =>
    replace({ page: undefined, "q": searchQuery.value || undefined, ...changes })
  const handleSearch = () => {
    cancelSearch()
    timer = setTimeout(() => { void filter() }, 300)
  }
  const handleClearSearch = () => {
    searchQuery.value = ""
    return filter()
  }
  const fetchPage = (page: number) =>
    store.fetchTranslations(teamSlug.value, projectSlug.value, {
      page,
      search: query.value,
      sort: sortOrder.value,
      missingOnly: missingOnly.value,
      qa: qaFilter.value,
    })
  const loadTranslations = async () => {
    const path = route.fullPath
    await fetchPage(currentPage.value)
    if (path === route.fullPath && !store.error && store.meta && currentPage.value > store.meta.last_page) {
      await replace({ page: store.meta.last_page > 1 ? store.meta.last_page : undefined })
    }
  }

  watch([teamSlug, projectSlug], () => {
    store.clearTranslations()
    cancelSearch()
    searchQuery.value = query.value
  }, { immediate: true })
  watch([teamSlug, projectSlug, query, missingOnly, qaFilter, sortOrder, currentPage], (next, previous) => {
    if (route.name === "project-translations") {
      cancelSearch()
      searchQuery.value = query.value
      const filtersChanged = next.slice(0, -1).some((value, position) => value !== previous[position])
      if (filtersChanged || currentPage.value !== store.meta?.current_page || store.isLoading) {
        void loadTranslations()
      }
    }
  }, { immediate: true })

  const navigate = async (direction: -1 | 1) => {
    if (position.value === undefined || nextIndex.value === undefined) {
      return
    }
    const neighbor = store.keys[direction === 1 ? nextIndex.value : position.value - 1]
    if (neighbor) {
      await replace({ key: neighbor.id })
      return
    }
    const page = currentPage.value + direction
    const path = route.fullPath
    await fetchPage(page)
    if (route.fullPath !== path || store.error) {
      if (route.name === "project-translations" && store.meta?.current_page !== currentPage.value) {
        await loadTranslations()
      }
      return
    }
    const key = store.keys.at(direction === 1 ? 0 : -1)
    if (!key || await replace({ page: page > 1 ? page : undefined, key: key.id })) {
      await loadTranslations()
    }
  }

  return {
    teamSlug, projectSlug, searchQuery, missingOnly, qaFilter, sortOrder, currentPage, keyId, selectedKey,
    canPrevious, canNext, rememberPosition, handleSearch, handleClearSearch, loadTranslations, navigate, replace, filter,
  }
}

export default useTranslationList
