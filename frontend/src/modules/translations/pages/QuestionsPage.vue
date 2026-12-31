<template>
  <AppPage title="Questions" :description="purpose" class="questions-page">
    <div v-if="open.isPending.value || answered.isPending.value || dismissed.isPending.value" class="page-state">
      <ProgressSpinner aria-label="Loading questions" />
    </div>
    <div v-else-if="!openQuestions || !answeredQuestions || !dismissedQuestions" class="page-state" role="alert">
      <p>Failed to load questions.</p>
      <Button label="Retry" severity="secondary" icon="pi pi-refresh" @click="refresh()" />
    </div>
    <EmptyState
      v-else-if="openQuestions.meta.total + answeredQuestions.meta.total + dismissedQuestions.meta.total === 0"
      illustration="activity"
      as="h2"
      title="No open questions"
    />
    <div v-else class="split" :class="{ 'shows-detail': selected && selected.id === route.query.question }">
      <nav ref="list" class="list" aria-label="Questions">
        <QuestionGroup
          :key="refusedPages"
          title="Open"
          :questions="openQuestions"
          :selected-id="selected?.id"
          @page="showOpenPage"
        />
        <div class="closed">
          <QuestionGroup
            v-if="answeredQuestions.meta.total > 0"
            title="Answered"
            collapsible
            :questions="answeredQuestions"
            :selected-id="selected?.id"
            @page="(value) => (answered.page.value = value)"
          />
          <QuestionGroup
            v-if="dismissedQuestions.meta.total > 0"
            title="Dismissed"
            collapsible
            :questions="dismissedQuestions"
            :selected-id="selected?.id"
            @page="(value) => (dismissed.page.value = value)"
          />
        </div>
      </nav>
      <div ref="detail" class="detail" tabindex="-1" role="region" aria-label="Selected question">
        <QuestionCard
          v-if="selected?.status === 'open'"
          :key="`${cardKey(selected)}-${discarded}`"
          ref="card"
          :question="selected"
          :pending="saving.has(selected.id)"
          :has-next="openQuestions.meta.total > 1"
          :failure="failures[selected.id] ?? null"
          @answer="(answer) => selected && mutation.mutate({ question: selected, answer })"
          @dismiss="mutation.mutate({ question: selected, answer: null })"
        />
        <ClosedQuestionCard
          v-else-if="selected"
          :key="`closed-${selected.id}`"
          :question="selected"
          :pending="saving.has(selected.id)"
          @reopen="reopen.mutate(selected)"
        />
        <EmptyState v-else illustration="activity" as="h2" title="No open questions" />
      </div>
    </div>
  </AppPage>
</template>

<script setup lang="ts">
import { useMutation, useQueryClient } from "@tanstack/vue-query"
import Button from "primevue/button"
import ProgressSpinner from "primevue/progressspinner"
import { useToast } from "primevue/usetoast"
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from "vue"
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from "vue-router"

import { isApiError } from "../../../api"
import AppPage from "../../../components/AppPage.vue"
import EmptyState from "../../../components/EmptyState.vue"
import type { TranslationQuestionData } from "../../../types/generated"
import { languageDisplayName } from "../../projects/languageTokens"
import { answerQuestion, dismissQuestion, questionsKey, reopenQuestion } from "../api/questions"
import type { QuestionAnswer } from "../api/questions"
import ClosedQuestionCard from "../components/ClosedQuestionCard.vue"
import QuestionCard from "../components/QuestionCard.vue"
import QuestionGroup from "../components/QuestionGroup.vue"
import { nextQuestionId, pendingLanguages } from "../logic/questions"
import useQuestionList from "../logic/useQuestionList"

interface Decision {
  question: TranslationQuestionData
  answer: QuestionAnswer | null
}

const purpose =
  "When CurlyDots needs additional information to decide how to translate something it can ask a question here."

const route = useRoute()
const router = useRouter()
const toast = useToast()
const queryClient = useQueryClient()
const teamSlug = computed(() => String(route.params.teamSlug))
const projectSlug = computed(() => String(route.params.projectSlug))
const open = useQuestionList(teamSlug, projectSlug, "open")
const answered = useQuestionList(teamSlug, projectSlug, "answered")
const dismissed = useQuestionList(teamSlug, projectSlug, "dismissed")
const openQuestions = open.data
const answeredQuestions = answered.data
const dismissedQuestions = dismissed.data
const failures = ref<Record<string, string>>({})
const saving = ref(new Set<string>())
const list = useTemplateRef<HTMLElement>("list")
const detail = useTemplateRef<HTMLElement>("detail")
const card = useTemplateRef<InstanceType<typeof QuestionCard>>("card")

/** The question in the URL, else the open one already on screen, so a refetch never swaps it under someone's answer. */
const shownId = ref<string>()
const selected = computed(() => {
  const openOnes = openQuestions.value?.data ?? []
  return (
    [...openOnes, ...(answeredQuestions.value?.data ?? []), ...(dismissedQuestions.value?.data ?? [])].find(
      ({ id }) => id === route.query.question,
    ) ??
    openOnes.find(({ id }) => id === shownId.value) ??
    openOnes[0]
  )
})
watch(selected, (question) => {
  shownId.value = question?.id
})
watch(
  () => route.query.question,
  () => {
    if (list.value?.offsetParent === null) {
      detail.value?.focus({ preventScroll: true })
    }
  },
  { flush: "post" },
)

/** A question that covers other texts than before starts over, so nobody answers for texts they have not seen. */
const cardKey = (question: TranslationQuestionData): string => [question.id, ...question.keys.map((key) => key.id)].join(",")

/** Counts discarded answers; part of the card's key, so a discarded answer is gone when its question shows again. */
const discarded = ref(0)
const hasUnsavedAnswer = () => card.value?.isDirty === true && !saving.value.has(selected.value?.id ?? "")
const canLeaveAnswer = (): boolean => {
  if (!hasUnsavedAnswer()) {
    return true
  }
  if (!globalThis.confirm("Discard your unsaved answer?")) {
    return false
  }
  discarded.value += 1
  return true
}
onBeforeRouteLeave(canLeaveAnswer)
onBeforeRouteUpdate((to, from) =>
  to.path === from.path && to.query.question === selected.value?.id ? true : canLeaveAnswer(),
)

const onBeforeUnload = (event: BeforeUnloadEvent) => {
  if (hasUnsavedAnswer()) {
    event.preventDefault()
  }
}
onMounted(() => globalThis.addEventListener("beforeunload", onBeforeUnload))
onBeforeUnmount(() => globalThis.removeEventListener("beforeunload", onBeforeUnload))

/** The paginator turns its page on its own; a new key turns it back when the person stays. */
const refusedPages = ref(0)
const showOpenPage = (value: number) => {
  if (canLeaveAnswer()) {
    open.page.value = value
  } else {
    refusedPages.value += 1
  }
}

const savedDetail = (question: TranslationQuestionData): string => {
  const languages = pendingLanguages(question).map((language) => languageDisplayName(language))
  return languages.length > 0
    ? `The next translation run updates ${new Intl.ListFormat("en").format(languages)}.`
    : "All translations of these texts were edited by a person and stay as they are."
}

const refresh = () => queryClient.invalidateQueries({ queryKey: questionsKey(teamSlug.value, projectSlug.value) })

const show = async (id: string | undefined) => {
  await router.replace({ query: id ? { question: id } : {} })
  detail.value?.focus({ preventScroll: true })
}

const reopen = useMutation({
  mutationFn: (question: TranslationQuestionData) => reopenQuestion(teamSlug.value, projectSlug.value, question.id),
  onMutate: (question) => {
    saving.value.add(question.id)
  },
  onSuccess: async (reopened, question) => {
    toast.add({
      severity: "success",
      summary: question.status === "answered" ? "Answer undone" : "Question reopened",
      detail:
        question.status === "answered"
          ? "The earlier AI translations are back, and the question is open again."
          : "You can answer it now.",
      life: 5000,
    })
    const wasShown = selected.value?.id === question.id
    await refresh()
    if (wasShown) {
      await show(reopened.id)
    }
  },
  onError: async (error) => {
    const message = isApiError(error) ? error.data?.message : undefined
    toast.add({ severity: "error", summary: "Could not reopen the question", detail: message || "Please try again.", life: 8000 })
    await refresh()
  },
  onSettled: (_data, _error, question) => {
    saving.value.delete(question.id)
  },
})

const mutation = useMutation({
  mutationFn: async ({ question, answer }: Decision) => {
    if (answer) {
      return answerQuestion(teamSlug.value, projectSlug.value, { questionId: question.id, ...answer })
    }
    await dismissQuestion(teamSlug.value, projectSlug.value, question.id)
    return null
  },
  onSuccess: async (saved, { question }) => {
    toast.add({
      severity: "success",
      summary: saved ? "Answer saved" : "Question dismissed",
      detail: saved ? savedDetail(saved) : "The current translations stay as they are.",
      life: 5000,
    })
    if (selected.value?.id === question.id) {
      await show(nextQuestionId(openQuestions.value?.data ?? [], question.id))
    }
    await refresh()
  },
  onError: async (error, { question }) => {
    const message = isApiError(error) ? error.data?.message : undefined
    const responseStatus = isApiError(error) ? error.response.status : null
    if (responseStatus === 404 || responseStatus === 409) {
      const detail = responseStatus === 409 ? message : "It was merged into another question."
      toast.add({ severity: "warn", summary: "This question changed", detail, life: 8000 })
      await refresh()
      return
    }
    failures.value = { ...failures.value, [question.id]: message || "Could not save. Please try again." }
  },
  onSettled: (_data, _error, { question }) => {
    saving.value.delete(question.id)
  },
  onMutate: ({ question }) => {
    const { [question.id]: _cleared, ...rest } = failures.value
    failures.value = rest
    saving.value.add(question.id)
  },
})
</script>

<style scoped>
.questions-page {
  display: flex;
  flex-direction: column;
  height: 100dvh;
}
.split {
  display: grid;
  flex: 1;
  grid-template-columns: 22rem minmax(0, 1fr);
  grid-template-rows: minmax(0, 1fr);
  min-height: 0;
}
.list {
  border-inline-end: 1px solid var(--p-content-border-color);
  overflow-y: auto;
}
/* Closed groups stay in reach at the bottom of a long list */
.closed:not(:has([aria-expanded="true"])) {
  position: sticky;
  bottom: 0;
  background: var(--p-surface-950);
}
.detail {
  min-width: 0;
  min-height: 0;
  outline: none;
}
/* Too narrow for both: the list, or the question chosen from it */
@media (max-width: 1080px) {
  .split {
    grid-template-columns: minmax(0, 1fr);
  }
  .list {
    border: 0;
  }
  .shows-detail .list,
  .split:not(.shows-detail) .detail {
    display: none;
  }
}
/* The app header sits above the page */
@media (max-width: 767px) {
  .questions-page {
    height: calc(100dvh - var(--bar-height));
  }
  .questions-page:has(.shows-detail) :deep(.description) {
    display: none;
  }
}
</style>
