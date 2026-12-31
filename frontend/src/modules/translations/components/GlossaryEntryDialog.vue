<template>
  <Dialog
    :visible="visible"
    modal
    :header="entry ? 'Edit glossary entry' : 'Add glossary entry'"
    :style="{ width: '50rem', maxWidth: '95vw' }"
    :closable="!mutation.isPending.value"
    :close-on-escape="!mutation.isPending.value"
    @update:visible="emit('update:visible', $event)"
    @show="reset"
  >
    <form :id="id" ref="form" novalidate @submit.prevent="mutation.mutate()">
      <div class="columns">
        <div class="column">
          <div class="field">
            <span :id="`${id}-source_language`" class="label">Source language</span>
            <LanguageTokenLabel class="language" :token="draft.source_language" />
            <small v-if="errors.source_language" class="error" role="alert">{{ errors.source_language }}</small>
          </div>

          <div class="field">
            <label :for="`${id}-term`">Term</label>
            <InputText
              :id="`${id}-term`"
              v-model="draft.term"
              dir="auto"
              maxlength="100"
              placeholder="e.g. order"
              :invalid="Boolean(errors.term)"
              :aria-describedby="`${id}-term-help`"
              autofocus
            />
            <small :id="`${id}-term-help`" :class="errors.term ? 'error' : 'help'">{{
              errors.term ?? `The word in ${languageDisplayName(draft.source_language || defaultLanguage)}`
            }}</small>
          </div>
        </div>

        <div class="column">
          <div class="field">
            <span :id="`${id}-target_language`" class="label">Target language</span>
            <LanguageTokenLabel v-if="entry" class="language" :token="draft.target_language" />
            <Select
              v-else
              v-model="draft.target_language"
              :options="targetLanguages"
              :option-label="(token: string) => languageDisplayName(token)"
              :aria-labelledby="`${id}-target_language`"
              :invalid="Boolean(errors.target_language)"
              :filter="targetLanguages.length > 8"
              placeholder="Select a language"
            />
            <small v-if="errors.target_language" class="error" role="alert">{{ errors.target_language }}</small>
          </div>

          <div class="senses">
            <div
              v-for="(sense, index) in draft.senses"
              :key="index"
              class="sense"
              role="group"
              :aria-label="`Translation ${index + 1}`"
            >
              <div class="field">
                <label :for="`${id}-translation-${index}`">Translation</label>
                <div class="translation">
                  <InputText
                    :id="`${id}-translation-${index}`"
                    v-model="sense.translation"
                    dir="auto"
                    maxlength="120"
                    :placeholder="index === 0 ? 'e.g. Bestellung' : 'e.g. Reihenfolge'"
                    :invalid="Boolean(errors[`senses.${index}.translation`])"
                    :aria-describedby="`${id}-translation-${index}-error`"
                  />
                  <Button
                    v-if="draft.senses.length > 1"
                    type="button"
                    icon="pi pi-times"
                    :aria-label="`Remove translation ${index + 1}`"
                    severity="secondary"
                    text
                    rounded
                    @click="removeSense(index)"
                  />
                </div>
                <small :id="`${id}-translation-${index}-error`" class="error">{{
                  errors[`senses.${index}.translation`]
                }}</small>
              </div>
              <div class="field">
                <label :for="`${id}-meaning-${index}`"
                  >When to use it{{ draft.senses.length > 1 ? "" : " (optional)" }}</label
                >
                <InputText
                  :id="`${id}-meaning-${index}`"
                  v-model="sense.meaning"
                  dir="auto"
                  maxlength="120"
                  :placeholder="index === 0 ? 'e.g. purchase by a customer' : 'e.g. position in a list'"
                  :invalid="Boolean(errors[`senses.${index}.meaning`])"
                  :aria-describedby="`${id}-meaning-${index}-error`"
                />
                <small :id="`${id}-meaning-${index}-error`" class="error">{{
                  errors[`senses.${index}.meaning`]
                }}</small>
              </div>
            </div>

            <div v-if="draft.senses.length < MAX_SENSES" class="add">
              <Button
                type="button"
                icon="pi pi-plus"
                label="Add another translation"
                severity="secondary"
                text
                size="small"
                @click="draft.senses.push(emptySense())"
              />
              <p class="help">Add one translation for each meaning that this word can have.</p>
            </div>
          </div>
        </div>
      </div>

      <p v-if="draft.source_language && draft.source_language !== defaultLanguage" class="note">
        This project translates from {{ languageDisplayName(defaultLanguage) }}. Entries for another source language
        have no effect until you make it the default language.
      </p>

      <Message v-if="failure" severity="error" :closable="false">{{ failure }}</Message>
    </form>

    <template #footer>
      <Button
        type="button"
        label="Cancel"
        severity="secondary"
        text
        :disabled="mutation.isPending.value"
        @click="emit('update:visible', false)"
      />
      <Button type="submit" :form="id" :label="entry ? 'Save' : 'Add entry'" :loading="mutation.isPending.value" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { useMutation } from "@tanstack/vue-query"
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import InputText from "primevue/inputtext"
import Message from "primevue/message"
import Select from "primevue/select"
import { nextTick, ref, useId, useTemplateRef } from "vue"

import { isApiError } from "../../../api"
import LanguageTokenLabel from "../../../components/LanguageTokenLabel.vue"
import type { GlossaryEntryData } from "../../../types/generated"
import { languageDisplayName } from "../../projects/languageTokens"
import { addGlossaryEntry, updateGlossaryEntry } from "../api/glossary"
import type { GlossaryDraft } from "../api/glossary"
import { emptySense, entryDraft, fieldErrors, MAX_SENSES } from "../logic/glossary"

const props = defineProps<{
  visible: boolean
  teamSlug: string
  projectSlug: string
  /** The entry to edit, or null to add one. */
  entry: GlossaryEntryData | null
  targetLanguages: string[]
  defaultLanguage: string
  /** Preselected for a new entry. */
  targetLanguage: string
}>()
const emit = defineEmits<{
  "update:visible": [value: boolean]
  saved: [draft: GlossaryDraft]
}>()

const id = useId()
const form = useTemplateRef<HTMLFormElement>("form")
const draft = ref<GlossaryDraft>(entryDraft(null, "", ""))
const errors = ref<Record<string, string>>({})
const failure = ref<string | null>(null)

const reset = () => {
  draft.value = entryDraft(props.entry, props.defaultLanguage, props.targetLanguage)
  errors.value = {}
  failure.value = null
}

const focusField = async (selector: string) => {
  await nextTick()
  form.value?.querySelector<HTMLElement>(selector)?.focus()
}

const removeSense = async (index: number) => {
  draft.value.senses.splice(index, 1)
  errors.value = {}
  await focusField(`[id="${id}-translation-${Math.min(index, draft.value.senses.length - 1)}"]`)
}

const mutation = useMutation({
  mutationFn: async () => {
    errors.value = {}
    failure.value = null
    await (props.entry
      ? updateGlossaryEntry(props.teamSlug, props.projectSlug, { ...draft.value, original_term: props.entry.term })
      : addGlossaryEntry(props.teamSlug, props.projectSlug, draft.value))
  },
  onSuccess: () => {
    emit("saved", draft.value)
    emit("update:visible", false)
  },
  onError: async (error) => {
    const body = isApiError(error) ? error.data : undefined
    errors.value = fieldErrors(body?.errors)
    if (isApiError(error) && error.response.status === 404) {
      failure.value = "Someone deleted this entry in the meantime. Close this dialog and add it again if you need it."
    } else if (Object.keys(errors.value).length === 0) {
      failure.value = body?.message || "Could not save the entry. Please try again."
    }
    await focusField('[aria-invalid="true"]')
  },
})
</script>

<style scoped>
form,
.senses,
.sense,
.field {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-content: start;
}
form,
.sense {
  gap: 1rem;
}
.columns {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  row-gap: 1.25rem;
}
/* Shares its rows with the other column, so the term lines up with the first translation. */
.column {
  display: grid;
  grid-row: span 2;
  grid-template-rows: subgrid;
  grid-template-columns: minmax(0, 1fr);
}
.senses {
  gap: 1.25rem;
}
.column:first-child {
  padding-inline-end: 1.5rem;
}
.column:last-child {
  padding-inline-start: 1.5rem;
  border-inline-start: 1px solid var(--p-content-border-color);
}
.sense + .sense {
  padding-block-start: 1.25rem;
  border-block-start: 1px solid var(--p-content-border-color);
}
.field {
  gap: 0.35rem;
}
.translation {
  display: flex;
  gap: 0.25rem;
}
.translation :deep(input) {
  flex: 1;
  min-width: 0;
}
p {
  margin: 0;
}
label,
.label {
  font-size: 0.9375rem;
  font-weight: 500;
}
.language {
  font-size: 1.125rem;
}
.help,
.note {
  color: var(--p-text-muted-color);
  font-size: 0.875rem;
}
.error {
  color: var(--danger);
  font-size: 0.875rem;
}
.error:empty {
  display: none;
}
.add {
  display: grid;
  justify-items: start;
  gap: 0.25rem;
}
@media (max-width: 600px) {
  .columns {
    grid-template-columns: minmax(0, 1fr);
  }
  .column:first-child {
    padding-inline-end: 0;
  }
  .column:last-child {
    padding-inline-start: 0;
    padding-block-start: 1.5rem;
    border-inline-start: 0;
    border-block-start: 1px solid var(--p-content-border-color);
  }
}
</style>
