<template>
  <Dialog
    :visible="visible"
    modal
    header="Add translated language"
    :style="{ width: '36rem', maxWidth: '95vw' }"
    @update:visible="emit('update:visible', $event)"
  >
    <p class="dialog-description">
      A translated language defines one target language for this project. When a translated language is added, all
      translation keys uploaded to this project will be translated to that language.
    </p>

    <div class="field">
      <label for="add-language-select">Language</label>

      <div class="add-language-picker">
        <template v-if="isCustomMode">
          <InputText
            id="add-language-custom-input"
            v-model="customInputModel"
            placeholder="Enter custom language, e.g. Klingon"
            class="w-full"
          />
          <Button type="button" label="Cancel" severity="secondary" text @click="emit('cancel-custom-mode')" />
        </template>

        <template v-else>
          <Select
            id="add-language-select"
            v-model="selectedTagModel"
            :options="options"
            optionLabel="name"
            optionValue="tag"
            filter
            :autoFilterFocus="true"
            :filterFields="['name', 'tag', 'search_text']"
            placeholder="Select target language"
            class="w-full"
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
        </template>
      </div>
    </div>

    <div class="field add-language-formality-field">
      <span class="formality-label">Formality</span>
      <small class="formality-description">
        In some languages, it's common to differentiate between different formalities. Here you can select which
        formality should be used. You can add the same language multiple times with different formalities.
      </small>
      <div class="formality-options">
        <label
          v-for="option in formalityOptions"
          :key="`add-language-${option.value}`"
          class="formality-option"
          :for="`add-language-formality-${option.value}`"
        >
          <RadioButton
            :inputId="`add-language-formality-${option.value}`"
            v-model="formalityModel"
            :value="option.value"
          />
          <span>{{ option.label }}</span>
        </label>
      </div>
    </div>

    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" text @click="emit('update:visible', false)" />
      <Button type="button" label="OK" :disabled="!canConfirm" @click="emit('confirm')" />
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { computed } from "vue"
import Button from "primevue/button"
import Dialog from "primevue/dialog"
import InputText from "primevue/inputtext"
import RadioButton from "primevue/radiobutton"
import Select from "primevue/select"
import type { LanguageCatalogEntry } from "../../api/languageCatalog"
import type { FormalitySelection } from "../../languageTokens"

interface Props {
  visible: boolean
  options: LanguageCatalogEntry[]
  selectedTag: string
  customInput: string
  formality: FormalitySelection
  isCustomMode: boolean
  canConfirm: boolean
}

interface Emits {
  (event: "update:visible", value: boolean): void
  (event: "update:selectedTag" | "update:customInput" | "filter", value: string): void
  (event: "update:formality", value: FormalitySelection): void
  (event: "hide" | "cancel-custom-mode" | "confirm"): void
}

const formalityOptions: { value: FormalitySelection; label: string }[] = [
  { value: "neutral", label: "Neutral" },
  { value: "formal", label: "Formal" },
  { value: "informal", label: "Informal" },
]

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

const selectedTagModel = computed({
  get: (): string => props.selectedTag,
  set: (value: string): void => emit("update:selectedTag", value),
})

const customInputModel = computed({
  get: (): string => props.customInput,
  set: (value: string): void => emit("update:customInput", value),
})

const formalityModel = computed({
  get: (): FormalitySelection => props.formality,
  set: (value: FormalitySelection): void => emit("update:formality", value),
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

.add-language-picker {
  align-items: center;
  display: grid;
  gap: 0.5rem;
  grid-template-columns: 1fr auto;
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

.add-language-formality-field {
  margin-top: 1.5rem;
}

.formality-label {
  font-size: 0.9375rem;
  font-weight: 500;
}

.formality-description {
  color: var(--p-text-muted-color);
  font-size: 0.8125rem;
  line-height: 1.4;
}

.formality-options {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
}

.formality-option {
  align-items: center;
  display: inline-flex;
  gap: 0.35rem;
}

.dialog-description {
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
  line-height: 1.4;
  margin: 0 0 1rem;
}

@media (max-width: 768px) {
  .add-language-picker {
    grid-template-columns: 1fr;
  }
}
</style>
