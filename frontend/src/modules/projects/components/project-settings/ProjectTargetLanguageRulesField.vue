<template>
  <div class="field">
    <label id="target-language-rules-label">Per-Language Rule Overrides</label>

    <div v-if="translatedLanguages.length === 0" class="rules-empty-state">
      Add translated languages to configure language-specific rules.
    </div>

    <div v-else class="rules-panel">
      <div class="rules-tabs">
        <button
          v-for="language in translatedLanguages"
          :key="language"
          type="button"
          class="rules-tab"
          :aria-pressed="language === activeLanguage"
          :class="{ 'rules-tab--active': language === activeLanguage }"
          @click="emit('set-active-language', language)"
        >
          <LanguageTokenLabel :token="language" :languageNames="languageNames" />
        </button>
      </div>

      <Textarea
        v-if="activeLanguage"
        id="target-language-rules-input"
        name="target_language_rules"
        :aria-label="`Translation rules for ${languageNames[activeLanguage] ?? activeLanguage}`"
        :modelValue="activeRuleValue"
        placeholder="Enter language-specific translation rules"
        autoResize
        rows="3"
        class="w-full"
        @update:modelValue="emit('update-active-rule', $event)"
      />
    </div>

    <small v-if="error" class="error-text">
      {{ error }}
    </small>
  </div>
</template>

<script setup lang="ts">
import Textarea from "primevue/textarea"
import LanguageTokenLabel from "../../../../components/LanguageTokenLabel.vue"

interface Props {
  translatedLanguages: string[]
  languageNames: Record<string, string>
  activeLanguage: string | null
  activeRuleValue: string
  error?: string
}

type Emits = (event: "set-active-language" | "update-active-rule", value: string) => void

defineProps<Props>()
const emit = defineEmits<Emits>()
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

.rules-empty-state {
  color: var(--p-text-muted-color);
  font-size: 0.9375rem;
}
.rules-panel {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: minmax(0, 1fr);
}
.rules-tabs {
  display: flex;
  gap: 0.25rem;
  overflow-x: auto;
  border-bottom: 1px solid var(--p-content-border-color);
}
.rules-tab {
  background: transparent;
  border: none;
  border-bottom: 2px solid transparent;
  color: var(--p-text-muted-color);
  cursor: pointer;
  font: inherit;
  font-size: 0.9375rem;
  white-space: nowrap;
  padding: 0.65rem 0.8rem;
}
.rules-tab:hover {
  background: var(--p-content-hover-background);
}
.rules-tab--active {
  border-color: var(--p-primary-color);
  color: var(--p-primary-color);
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}
</style>
