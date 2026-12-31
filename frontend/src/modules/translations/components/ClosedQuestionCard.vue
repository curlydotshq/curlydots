<template>
  <QuestionDetail as="article" :title="question.question">
    <template #answer>
      <p>
        <template v-if="question.status === 'answered'">
          <strong>{{ question.answer }}</strong>
          <small>{{ byline }}</small>
        </template>
        <small v-else>Dismissed. The current translations stay as they are.</small>
      </p>
      <Button
        class="reopen"
        :label="question.status === 'answered' ? 'Undo answer' : 'Reopen question'"
        icon="pi pi-undo"
        severity="secondary"
        :loading="pending"
        @click="emit('reopen')"
      />
    </template>
    <ul>
      <li v-for="item in question.keys" :key="item.id">
        <div>
          <strong>{{ item.source_value }}</strong> <code>{{ item.key }}</code>
        </div>
        <div v-for="translation in item.translations" :key="translation.language_code" class="translation">
          <LanguageTokenLabel :token="translation.language_code" />
          <span v-if="translation.effect === 'changed'">
            <del>{{ translation.previous_value }}</del> <i class="pi pi-arrow-right" role="img" aria-label="changed to" />
            <ins>{{ translation.answer_value }}</ins>
            <small v-if="translation.value !== translation.answer_value"> Changed again since: {{ translation.value }}</small>
          </span>
          <span v-else>{{ translation.value }} <small>{{ labels[translation.effect ?? ""] }}</small></span>
        </div>
      </li>
    </ul>
  </QuestionDetail>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import { computed } from "vue"

import LanguageTokenLabel from "../../../components/LanguageTokenLabel.vue"
import type { TranslationQuestionData } from "../../../types/generated"
import QuestionDetail from "./QuestionDetail.vue"

const props = defineProps<{ question: TranslationQuestionData; pending: boolean }>()
const emit = defineEmits<{ reopen: [] }>()

const labels: Record<string, string> = {
  kept: "Edited by a person, not changed",
  pending: "Waiting for the next translation run",
  unchanged: "Fits the answer",
  superseded: "A newer answer applies",
}

const byline = computed(() => {
  const person = props.question.answered_by ?? "a former member"
  const date = props.question.answered_at
    ? new Date(props.question.answered_at).toLocaleDateString("en", { dateStyle: "medium" })
    : ""
  return `Answered by ${person}${props.question.answered_via === "mcp" ? " through a coding agent" : ""}, ${date}`
})
</script>

<style scoped>
p {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.15rem 0.75rem;
  margin: -0.75rem 0 0;
  overflow-wrap: anywhere;
}
.reopen {
  justify-self: start;
}
ul {
  margin: 0;
  padding: 0;
  list-style: none;
}
li {
  overflow-wrap: anywhere;
  padding: 0.875rem 0;
  border-top: 1px solid var(--p-content-border-color);
}
li:first-child {
  padding-top: 0;
  border-top: 0;
}
code {
  margin-inline-start: 0.35rem;
  font-size: 0.875rem;
}
code,
small,
del,
.translation .language-token-label {
  color: var(--p-text-muted-color);
}
.translation {
  display: grid;
  grid-template-columns: minmax(5rem, 8rem) minmax(0, 1fr);
  gap: 0.75rem;
  margin-top: 0.25rem;
  font-size: 0.9375rem;
}
ins {
  font-weight: 500;
  text-decoration: none;
}
.pi-arrow-right {
  margin: 0 0.25rem;
  font-size: 0.8125rem;
}
</style>
