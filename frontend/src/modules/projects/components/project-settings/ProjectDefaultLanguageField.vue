<template>
  <div class="field">
    <label id="default-language-select-label">Default Language</label>
    <Select
      aria-labelledby="default-language-select-label"
      v-model="selectedTagModel"
      :options="options"
      optionLabel="name"
      optionValue="tag"
      filter
      :autoFilterFocus="true"
      :filterFields="['name', 'tag', 'search_text']"
      placeholder="Select default language"
      class="w-full"
      :invalid="!!error"
      @filter="handleFilter"
      @hide="emit('hide')"
    >
      <template #option="{ option }">
        <div class="language-option">
          <span class="language-option-name">{{ option.name }}</span>
          <span class="language-option-tag">{{ option.tag }}</span>
        </div>
      </template>
    </Select>

    <InputText
      v-if="selectedTagModel === customLanguageTag"
      v-model="customLanguageInputModel"
      placeholder="Enter custom language, e.g. Klingon"
      class="w-full"
    />

    <small v-if="error" class="error-text">
      {{ error }}
    </small>
  </div>
</template>

<script setup lang="ts">
import { computed } from "vue"
import InputText from "primevue/inputtext"
import Select from "primevue/select"
import type { LanguageCatalogEntry } from "../../api/languageCatalog"

interface Props {
  options: LanguageCatalogEntry[]
  selectedTag: string
  customLanguageInput: string
  customLanguageTag: string
  error?: string
}

interface Emits {
  (event: "update:selectedTag" | "update:customLanguageInput" | "filter", value: string): void
  (event: "hide"): void
}

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

const selectedTagModel = computed({
  get: (): string => props.selectedTag,
  set: (value: string): void => emit("update:selectedTag", value),
})

const customLanguageInputModel = computed({
  get: (): string => props.customLanguageInput,
  set: (value: string): void => emit("update:customLanguageInput", value),
})

const handleFilter = (event: { value: string }): void => {
  emit("filter", String(event.value ?? ""))
}
</script>

<style scoped>
.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.field label {
  font-size: 0.9375rem;
  font-weight: 500;
}

.w-full {
  width: 100%;
}

.language-option {
  align-items: center;
  display: flex;
  justify-content: space-between;
  width: 100%;
}

.language-option-name {
  font-size: 0.9375rem;
}

.language-option-tag {
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
  margin-left: 0.75rem;
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}
</style>
