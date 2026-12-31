import { useQuery } from "@tanstack/vue-query"
import { computed, ref, watch } from "vue"
import type { Ref } from "vue"

import { fetchQuestions, questionsKey } from "../api/questions"
import type { QuestionStatus } from "../api/questions"

/** One page of a project's open or answered questions. */
const useQuestionList = (teamSlug: Ref<string>, projectSlug: Ref<string>, status: QuestionStatus) => {
  const page = ref(1)
  watch([teamSlug, projectSlug], () => {
    page.value = 1
  })

  const { data, isPending, isError, refetch } = useQuery({
    queryKey: computed(() => [...questionsKey(teamSlug.value, projectSlug.value), status, page.value]),
    queryFn: () => fetchQuestions(teamSlug.value, projectSlug.value, { status, page: page.value }),
    placeholderData: (previous, query) =>
      query?.queryKey[1] === teamSlug.value && query.queryKey[2] === projectSlug.value ? previous : undefined,
  })
  watch(data, (value) => {
    if (value && page.value > value.meta.last_page) {
      page.value = value.meta.last_page
    }
  })

  return { page, data, isPending, isError, refetch }
}

export default useQuestionList
