<template>
  <div class="field">
    <div class="translated-languages-header">
      <label>Translated Languages</label>
    </div>

    <div v-if="translatedLanguages.length > 0" class="translated-languages-tags">
      <div v-for="language in translatedLanguages" :key="language" class="translated-language-pill">
        <LanguageTokenLabel class="language-label" :token="language" :languageNames="languageNames" />
        <Button
          type="button"
          icon="pi pi-times"
          :aria-label="`Remove ${languageDisplayName(language, languageNames)}`"
          severity="secondary"
          text
          class="remove-language"
          @click="emit('remove-language', language)"
        />
      </div>
    </div>

    <div class="translated-languages-actions">
      <Button
        type="button"
        icon="pi pi-plus"
        label="Add language"
        size="small"
        outlined
        @click="emit('add-language')"
      />
    </div>

    <small v-if="error" class="error-text">
      {{ error }}
    </small>
    <small v-if="catalogError" class="error-text">
      {{ catalogError }}
    </small>
  </div>
</template>

<script setup lang="ts">
import Button from "primevue/button"
import LanguageTokenLabel from "../../../../components/LanguageTokenLabel.vue"

import { languageDisplayName } from "../../languageTokens"

interface Props {
  translatedLanguages: string[]
  languageNames: Record<string, string>
  error?: string
  catalogError?: string
}

interface Emits {
  (event: "add-language"): void
  (event: "remove-language", language: string): void
}

defineProps<Props>()
const emit = defineEmits<Emits>()
</script>

<style scoped>
.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.translated-languages-header {
  display: block;
}

.translated-languages-header label {
  font-size: 0.9375rem;
  font-weight: 500;
  margin: 0;
}

.translated-languages-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.translated-language-pill {
  align-items: center;
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  display: inline-flex;
  gap: 0.35rem;
  padding: 0.15rem 0.35rem 0.15rem 0.65rem;
}

.translated-languages-actions {
  display: flex;
  justify-content: flex-start;
  margin-top: 0.5rem;
}

.language-label {
  font-size: 0.875rem;
  white-space: nowrap;
}

.remove-language {
  width: 1.75rem;
  height: 1.75rem;
  padding: 0;
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}
</style>
