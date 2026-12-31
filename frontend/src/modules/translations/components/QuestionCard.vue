<template>
  <QuestionDetail as="form" :title="question.question" :aria-label="question.question" @submit.prevent="submit">
    <template #answer>
      <fieldset class="choices">
        <legend class="sr-only">Answer</legend>
        <label v-for="(suggestion, index) in question.suggested_answers" :key="suggestion" class="choice">
          <RadioButton v-model="choice" :input-id="`${id}-${index}`" :name="`${id}-answer`" :value="suggestion" @change="error = null" />
          {{ suggestion }}
        </label>
        <label class="choice">
          <RadioButton v-model="choice" :input-id="`${id}-other`" :name="`${id}-answer`" :value="OTHER" @change="error = null" />
          Something else
        </label>
        <div v-if="choice === OTHER" class="other">
          <label :for="`${id}-text`">What does it mean?</label>
          <InputText
            :id="`${id}-text`"
            v-model="otherText"
            maxlength="500"
            :invalid="error !== null"
            :aria-describedby="error ? `${id}-error` : undefined"
            @input="error = null"
          />
        </div>
      </fieldset>
      <p v-if="error || failure" :id="`${id}-error`" class="error" role="alert">{{ error ?? failure }}</p>
      <div class="actions">
        <Button type="submit" :label="hasNext ? 'Save and next' : 'Save answer'" :loading="pending" />
        <Button type="button" label="Dismiss" severity="secondary" text :disabled="pending" @click="emit('dismiss')" />
        <p v-if="question.kept_languages.length" class="note">Translations a person edited stay as they are.</p>
      </div>
    </template>

    <fieldset class="keys">
      <legend>{{ question.keys.length === 1 ? "Used in" : `Applies to ${included.length} of ${question.keys.length} keys` }}</legend>
      <div v-for="item in visibleKeys" :key="item.id" class="key">
        <Checkbox v-if="question.keys.length > 1" v-model="included" :input-id="`${id}-${item.id}`" :value="item.id" @change="error = null" />
        <div class="key-body">
          <component :is="question.keys.length > 1 ? 'label' : 'div'" :for="question.keys.length > 1 ? `${id}-${item.id}` : undefined">
            <strong>{{ item.source_value }}</strong> <code>{{ item.key }}</code>
          </component>
          <p class="translations">
            <span v-for="translation in item.translations" :key="translation.language_code">
              <LanguageTokenLabel :token="translation.language_code" />: {{ translation.value }}
              <small v-if="!translation.is_ai_translation">(edited by a person)</small>
            </span>
          </p>
          <QuestionContext :context="item.context" />
        </div>
      </div>
      <Button
        v-if="hiddenCount > 0"
        type="button"
        class="more"
        :label="`Show ${hiddenCount} more ${hiddenCount === 1 ? 'key' : 'keys'}`"
        severity="secondary"
        text
        size="small"
        @click="showAll = true"
      />
    </fieldset>
  </QuestionDetail>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import Checkbox from "primevue/checkbox"
import InputText from "primevue/inputtext"
import RadioButton from "primevue/radiobutton"
import { computed, ref, useId } from "vue"

import LanguageTokenLabel from "../../../components/LanguageTokenLabel.vue"
import type { TranslationQuestionData } from "../../../types/generated"
import type { QuestionAnswer } from "../api/questions"
import QuestionContext from "./QuestionContext.vue"
import QuestionDetail from "./QuestionDetail.vue"

const OTHER = Symbol("other")
const COLLAPSED_KEYS = 5

const props = defineProps<{
  question: TranslationQuestionData
  pending: boolean
  hasNext: boolean
  failure: string | null
}>()
const emit = defineEmits<{
  answer: [answer: QuestionAnswer]
  dismiss: []
}>()

const id = useId()
const choice = ref<string | typeof OTHER | null>(null)
const otherText = ref("")
const included = ref(props.question.keys.map((key) => key.id))
const showAll = ref(false)
const error = ref<string | null>(null)
const visibleKeys = computed(() => (showAll.value ? props.question.keys : props.question.keys.slice(0, COLLAPSED_KEYS)))
const hiddenCount = computed(() => props.question.keys.length - visibleKeys.value.length)

const isDirty = computed(() => choice.value !== null || included.value.length !== props.question.keys.length)
defineExpose({ isDirty })

const submit = () => {
  const answer = choice.value === OTHER ? otherText.value.trim() : choice.value
  if (!answer || typeof answer !== "string") {
    error.value = choice.value === OTHER ? "Describe what the text means." : "Choose an answer, or dismiss the question."
    return
  }
  if (included.value.length === 0) {
    error.value = "Select at least one key, or dismiss the question."
    return
  }
  const excluded = props.question.keys.map((key) => key.id).filter((key) => !included.value.includes(key))
  emit("answer", { answer, key_ids: included.value, excluded_key_ids: excluded })
}
</script>

<style scoped>
p,
fieldset {
  margin: 0;
}
fieldset {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 0.25rem;
  min-width: 0;
  padding: 0;
  border: 0;
}
legend {
  margin-bottom: 0.5rem;
  padding: 0;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.choices {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}
.choice {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  min-height: 2.75rem;
  box-sizing: border-box;
  padding: 0.5rem 0.875rem;
  border: 1px solid var(--p-surface-600);
  border-radius: var(--p-content-border-radius);
  overflow-wrap: anywhere;
  cursor: pointer;
}
.choice:hover {
  background: var(--p-content-hover-background);
}
.choice:has(:checked) {
  border-color: var(--p-primary-color);
  background: var(--p-highlight-background);
}
.other {
  display: grid;
  gap: 0.35rem;
  flex-basis: 100%;
  max-width: 32rem;
  margin-top: 0.5rem;
  font-size: 0.9375rem;
}
.key {
  display: flex;
  align-items: flex-start;
  gap: 0.6rem;
  padding: 0.875rem 0;
  border-top: 1px solid var(--p-content-border-color);
}
.more {
  justify-self: start;
}
.key-body {
  min-width: 0;
  overflow-wrap: anywhere;
}
code {
  margin-inline-start: 0.35rem;
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.translations {
  display: flex;
  flex-wrap: wrap;
  gap: 0.15rem 1.25rem;
  margin-top: 0.25rem;
  font-size: 0.9375rem;
}
.translations small,
.translations .language-token-label,
.note {
  color: var(--p-text-muted-color);
}
.note {
  flex: 1 1 16rem;
  font-size: 0.875rem;
}
.error {
  color: var(--danger);
  font-size: 0.9375rem;
}
.actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.75rem 0.5rem;
}
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  margin: -1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
